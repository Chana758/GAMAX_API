<?php

namespace App\Services;

use App\Exceptions\BakongException;
use App\Exceptions\BakongForbidden;
use App\Models\KhqrCode;
use App\Models\Order;
use App\Models\Payment;
use App\Support\Khqr;
use App\Support\ShopRules;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * KHQR orders paid and confirmed without staff:
 * 1. qrFor(): a QR with the exact amount (USD or riel), the order number and an expiry.
 * 2. check(): ask Bakong whether that QR was paid (by its MD5). The storefront asks
 *    every few seconds while the customer looks at it; the scheduler asks for the others.
 * 3. A payment is recorded (source "bakong") only when the amount, the currency and the
 *    receiving account match the QR. Anything else is kept as a "problem" for staff.
 */
class KhqrPaymentService
{
    public const PAID = 'paid';
    public const UNPAID = 'unpaid';
    public const PROBLEM = 'problem';   // money arrived, but not as the QR asked: staff check it
    public const UNKNOWN = 'unknown';   // Bakong did not answer (or daily limit): try again later

    // A payment started just before the QR expired can still arrive a little later
    private const GRACE_MINUTES = 2;

    // Set for a day when Bakong refuses check_transaction_by_md5_list (HTTP 403) but answers
    // check_transaction_by_md5: QRs are then asked one by one, and a customer's page asks
    // only about its own newest QR (the scheduler still looks at all of them).
    public const LIST_REFUSED = 'bakong:md5-list-refused';

    public function __construct(
        private readonly BakongClient $bakong,
        private readonly OrderPaymentService $payments,
    ) {
    }

    public function enabled(): bool
    {
        return $this->bakong->enabled();
    }

    /** The QR to show: the current one when it is still fresh, otherwise a new one. */
    public function qrFor(Order $order, string $currency): KhqrCode
    {
        $currency = strtoupper($currency);

        return DB::transaction(function () use ($order, $currency) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if (! self::waitsForPayment($order)) {
                throw ValidationException::withMessages([
                    'payment' => 'This order is not waiting for a payment. Please contact us if you have paid.',
                ]);
            }

            [$amount, $rate] = $this->amountFor($order, $currency);
            $account = $this->accountFor($currency);

            $current = $order->khqrCodes()->unpaid()
                ->where('currency', $currency)
                ->where('amount', $amount)
                ->where('account_id', $account)
                ->where('expires_at', '>', now()->addMinute())
                ->latest('id')
                ->first();
            if ($current) {
                return $current;
            }

            $expires = now()->addMinutes(max((int) config('bakong.qr_minutes', 15), 1));
            if ($order->payment_due_at && $expires->gt($order->payment_due_at)) {
                $expires = $order->payment_due_at->copy();
            }

            $built = Khqr::individual([
                'account_id'          => $account,
                'account_information' => config('bakong.account_info'),
                'acquiring_bank'      => config('bakong.acquiring_bank'),
                'merchant_name' => (string) config('bakong.merchant_name', 'GAMMAX'),
                'merchant_city' => (string) config('bakong.merchant_city', 'Phnom Penh'),
                'currency'      => $currency,
                'amount'        => $amount,
                'bill_number'   => $order->number,
                'created_at_ms' => now()->getTimestampMs(),
                'expires_at_ms' => $expires->getTimestampMs(),
            ]);

            // What the customer is asked to pay now (shown to staff too)
            $order->update([
                'payment_amount'        => $amount,
                'payment_currency'      => $currency,
                'payment_exchange_rate' => $rate,
            ]);

            return $order->khqrCodes()->create([
                'currency'      => $currency,
                'amount'        => $amount,
                'exchange_rate' => $rate,
                'account_id'    => $account,
                'qr'            => $built['qr'],
                'md5'           => $built['md5'],
                'expires_at'    => $expires,
            ]);
        });
    }

    /**
     * The customer's payment page asks every few seconds. Bakong is asked at most once
     * every `bakong.check_every` seconds for the whole shop, and that one request checks
     * every waiting QR (this customer's and everyone else's). Otherwise the answer
     * comes from the database. Returns self::PAID|UNPAID|PROBLEM|UNKNOWN for this order.
     */
    public function checkForCustomer(Order $order): string
    {
        $known = $this->knownStatus($order);
        if ($known !== null) {
            return $known;
        }

        if (! $this->bakong->canCheckAutomatically()) {
            return self::UNKNOWN; // daily limit: the customer can still tap "I've paid"
        }
        if (! $this->claimCheckSlot()) {
            // Checked a moment ago (for this or another customer): same answer until the next check
            return Cache::has('bakong:last-failed') ? self::UNKNOWN : self::UNPAID;
        }

        $codes = $this->openCodes()
            ->sortByDesc(fn (KhqrCode $c) => $c->order_id === $order->id) // this order first if more than 50
            ->take(BakongClient::BATCH_SIZE);
        if (Cache::has(self::LIST_REFUSED)) {
            // One request per QR: only the QR this customer sees now (the newest), to keep within the daily limit
            $codes = $codes->where('order_id', $order->id)->sortByDesc('id')->take(1)->values();
        }
        $results = $this->checkCodes($codes);

        return $this->statusOf($order, $results);
    }

    /**
     * Scheduler (every minute): QRs whose payment page was closed. Asks Bakong only when
     * a QR is due (3 minutes old and not checked for 6 minutes, or just closed and never
     * checked since), and then checks every waiting QR in the same request.
     * Returns [status => count] of the QRs checked.
     */
    public function checkPending(): array
    {
        $counts = [self::PAID => 0, self::UNPAID => 0, self::PROBLEM => 0, self::UNKNOWN => 0];
        if (! $this->enabled() || ! $this->bakong->canCheckAutomatically()) {
            return $counts;
        }

        $open = $this->openCodes();
        $closing = $this->codesToCloseCheck();
        $due = $open->contains(fn (KhqrCode $c) => $c->created_at->lte(now()->subMinutes(3))
                && (! $c->checked_at || $c->checked_at->lte(now()->subMinutes(6))))
            || $closing->isNotEmpty();

        if (! $due || ! $this->claimCheckSlot()) {
            return $counts;
        }

        $codes = $closing->concat($open)->unique('id')->take(BakongClient::BATCH_SIZE);
        foreach ($this->checkCodes($codes) as $status) {
            $counts[$status]++;
        }

        return $counts;
    }

    /**
     * Last look before overdue orders are cancelled. A QR already checked after it
     * closed (expiry + grace) is surely unpaid and costs nothing; the others are asked
     * in one request (it may use the reserved requests). Returns the order ids to keep:
     * paid meanwhile, money for staff to check, or Bakong did not answer.
     */
    public function ordersToKeep(array $orderIds): array
    {
        if ($orderIds === [] || ! $this->enabled()) {
            return [];
        }

        $codes = KhqrCode::whereIn('order_id', $orderIds)->whereNull('paid_at')->get();
        $keep = $codes->whereNotNull('problem')->pluck('order_id')->all();

        $toAsk = $codes->whereNull('problem')->reject(fn (KhqrCode $c) => $this->isSurelyUnpaid($c))->values();
        foreach ($toAsk->chunk(BakongClient::BATCH_SIZE) as $chunk) {
            foreach ($this->checkCodes($chunk, priority: true) as $codeId => $status) {
                if ($status !== self::UNPAID) {
                    $keep[] = $chunk->firstWhere('id', $codeId)->order_id;
                }
            }
        }

        return array_values(array_unique($keep));
    }

    /**
     * The customer wants to cancel: did they pay a moment ago? A payment found is recorded,
     * and the order can't be cancelled by the customer any more. When Bakong does not answer
     * the cancel goes on; codesToCloseCheck() still looks once after the QR closed.
     */
    public function checkBeforeCancel(Order $order): void
    {
        if (! $this->enabled() || $order->status !== Order::PENDING) {
            return;
        }

        $codes = $order->khqrCodes()->unpaid()->latest('id')->limit(BakongClient::BATCH_SIZE)->get()
            ->reject(fn (KhqrCode $c) => $this->isSurelyUnpaid($c))
            ->values();

        $this->checkCodes($codes);
    }

    /**
     * Ask Bakong about these QRs (one request: by MD5, or the MD5 list for several)
     * and record each payment found. Returns [code id => status].
     */
    public function checkCodes($codes, bool $priority = false): array
    {
        $results = [];
        $ask = collect();
        foreach ($codes as $code) {
            if ($code->paid_at) {
                $results[$code->id] = self::PAID;
            } elseif ($code->problem) {
                $results[$code->id] = self::PROBLEM;
            } else {
                $ask->push($code);
            }
        }
        if ($ask->isEmpty()) {
            return $results;
        }

        try {
            $found = $this->lookUp($ask, $priority);
        } catch (BakongException $e) {
            Log::warning('KHQR check failed', ['codes' => $ask->pluck('id')->all(), 'error' => $e->getMessage()]);
            Cache::put('bakong:last-failed', true, max((int) config('bakong.check_every', 30), 30));

            return $results + $ask->mapWithKeys(fn ($c) => [$c->id => self::UNKNOWN])->all();
        }

        Cache::forget('bakong:last-failed');
        KhqrCode::whereKey($ask->pluck('id'))->update(['checked_at' => now()]);

        foreach ($ask as $code) {
            $tx = $found[$code->md5] ?? null;
            if ($tx === null) {
                $results[$code->id] = self::UNPAID;
                continue;
            }

            // The list said "paid" without the details: one more request for this QR only
            if (! isset($tx['amount'], $tx['currency'])) {
                try {
                    $tx = $this->bakong->transactionByMd5($code->md5, true);
                } catch (BakongException $e) {
                    Log::warning('KHQR paid, details not loaded', ['code' => $code->id, 'error' => $e->getMessage()]);
                    $results[$code->id] = self::UNKNOWN;
                    continue;
                }
                if ($tx === null) {
                    $results[$code->id] = self::UNPAID;
                    continue;
                }
            }

            $results[$code->id] = $this->settle($code, $tx);
        }

        return $results;
    }

    /** The order's answer from the database alone, or null when Bakong has to be asked. */
    /**
     * [md5 => null | transaction]: one request (one QR, or the MD5 list for several).
     * When Bakong refuses the list (HTTP 403) but answers for a single QR, each QR is asked
     * on its own, and the list is not tried again for a day.
     */
    private function lookUp($ask, bool $priority): array
    {
        if ($ask->count() === 1) {
            return [$ask->first()->md5 => $this->bakong->transactionByMd5($ask->first()->md5, $priority)];
        }

        $listRefused = Cache::has(self::LIST_REFUSED);
        if (! $listRefused) {
            try {
                return $this->bakong->transactionsByMd5List($ask->pluck('md5')->all(), $priority);
            } catch (BakongForbidden) {
                $listRefused = true; // maybe only the list: try the QRs one by one below
            }
        }

        $found = [];
        foreach ($ask as $code) {
            $found[$code->md5] = $this->bakong->transactionByMd5($code->md5, $priority);

            if (! Cache::has(self::LIST_REFUSED)) {
                // A single QR worked where the list was refused: it is the list, not the IP or token
                Log::info('Bakong refuses the MD5 list for this token: checking each QR on its own for a day.');
                Cache::put(self::LIST_REFUSED, true, now()->addDay());
            }
        }

        return $found;
    }

    private function knownStatus(Order $order): ?string
    {
        $codes = $order->khqrCodes()->get();
        if ($codes->whereNotNull('paid_at')->isNotEmpty()) {
            return self::PAID;
        }
        if ($codes->whereNotNull('problem')->isNotEmpty()) {
            return self::PROBLEM;
        }
        if (in_array($order->payment_status, [Order::PAYMENT_PAID, Order::PAYMENT_OVERPAID], true)) {
            return self::PAID; // recorded by staff
        }
        if (! $this->isOpenOrder($order) || $codes->filter(fn ($c) => $this->isOpen($c))->isEmpty()) {
            return self::UNPAID;
        }

        return null;
    }

    private function statusOf(Order $order, array $results): string
    {
        $mine = $order->khqrCodes()->pluck('id')->all();
        $statuses = array_intersect_key($results, array_flip($mine));

        foreach ([self::PAID, self::PROBLEM, self::UNKNOWN] as $status) {
            if (in_array($status, $statuses, true)) {
                return $status;
            }
        }

        return self::UNPAID;
    }

    /**
     * One automatic check per `check_every` seconds for the whole shop.
     * Cache::add is atomic: only the first request in the window gets true.
     */
    private function claimCheckSlot(): bool
    {
        $seconds = (int) config('bakong.check_every', 30);

        return $seconds <= 0 || Cache::add('bakong:check-slot', now()->timestamp, $seconds);
    }

    /** QRs that can still be paid (or were paid just now), of orders still waiting. */
    private function openCodes()
    {
        return KhqrCode::unpaid()
            ->where('expires_at', '>', now()->subMinutes(self::GRACE_MINUTES))
            ->whereHas('order', fn ($q) => $q->where('status', Order::PENDING))
            ->latest('id')
            ->limit(200)
            ->get();
    }

    /**
     * QRs closed in the last day that were never checked after closing: one last look.
     * Cancelled orders too: the QR could still be paid after the cancel, and that money
     * has to show up under "to refund".
     */
    private function codesToCloseCheck()
    {
        return KhqrCode::unpaid()
            ->where('expires_at', '<=', now()->subMinutes(self::GRACE_MINUTES))
            ->where('expires_at', '>', now()->subDay())
            ->whereHas('order', fn ($q) => $q->whereIn('status', [Order::PENDING, Order::CANCELLED]))
            ->get()
            ->reject(fn (KhqrCode $c) => $this->isSurelyUnpaid($c))
            ->values();
    }

    private function isOpen(KhqrCode $code): bool
    {
        return ! $code->paid_at && ! $code->problem && $code->expires_at->gt(now()->subMinutes(self::GRACE_MINUTES));
    }

    private function isOpenOrder(Order $order): bool
    {
        return $order->status === Order::PENDING;
    }

    /**
     * Bank apps refuse an expired KHQR, so a QR found unpaid after expiry + grace
     * can't be paid any more: no need to ask Bakong again.
     */
    private function isSurelyUnpaid(KhqrCode $code): bool
    {
        return ! $code->paid_at && ! $code->problem && $code->checked_at
            && $code->checked_at->gte($code->expires_at->copy()->addMinutes(self::GRACE_MINUTES));
    }

    /** KHQR order that can still be paid (also "partially paid": the rest can be paid). */
    public static function waitsForPayment(Order $order): bool
    {
        return $order->payment_method !== 'cod'
            && $order->status === Order::PENDING
            && in_array($order->payment_status, [Order::PAYMENT_UNPAID, Order::PAYMENT_SUBMITTED, Order::PAYMENT_PARTIAL], true)
            && $order->balanceDue() > 0
            && ($order->payment_due_at === null || $order->payment_due_at->isFuture());
    }

    /** [amount the QR asks, riel rate or null]. Riel is rounded up to 100 (the smallest note in use). */
    private function amountFor(Order $order, string $currency): array
    {
        $dueCents = ShopRules::cents($order->balanceDue());

        if ($currency === 'KHR') {
            $rate = ShopRules::khrPerUsd();

            return [ShopRules::rielFor($dueCents, $rate), $rate];
        }

        if ($currency === 'USD') {
            return [ShopRules::dollars($dueCents), null];
        }

        throw ValidationException::withMessages(['currency' => 'Choose USD or KHR.']);
    }

    private function accountFor(string $currency): string
    {
        if (! in_array($currency, ShopRules::payCurrencies(), true)) {
            throw ValidationException::withMessages(['currency' => "Payment in {$currency} is not available."]);
        }

        return trim((string) config('bakong.account_id'));
    }

    /**
     * Did the money go to the shop? Bakong may name the shared bank ID (khqr@aclb)
     * or the account itself, so the account number also counts as a match.
     */
    private function isShopAccount(string $to, KhqrCode $code): bool
    {
        if (strcasecmp($to, $code->account_id) === 0) {
            return true;
        }

        $info = trim((string) config('bakong.account_info'));

        return $info !== '' && str_contains(preg_replace('/\D/', '', $to), preg_replace('/\D/', '', $info));
    }

    /** What is wrong with a payment found for this QR, or null when it matches. */
    private function mismatch(KhqrCode $code, array $tx): ?string
    {
        $currency = strtoupper((string) ($tx['currency'] ?? ''));
        if ($currency !== $code->currency) {
            return "Paid in {$currency}, the QR asked {$code->currency}.";
        }

        $paid = (float) ($tx['amount'] ?? 0);
        $asked = (float) $code->amount;
        $same = $code->currency === 'KHR' ? (int) round($paid) === (int) round($asked) : ShopRules::cents($paid) === ShopRules::cents($asked);
        if (! $same) {
            return "Paid {$paid} {$currency}, the QR asked {$asked}.";
        }

        $to = trim((string) ($tx['toAccountId'] ?? ''));
        if ($to !== '' && ! $this->isShopAccount($to, $code)) {
            return "Paid to {$to}, the QR asked {$code->account_id}.";
        }

        return null;
    }

    private function settle(KhqrCode $code, array $tx): string
    {
        $hash = trim((string) ($tx['hash'] ?? '')) ?: null;
        $payer = isset($tx['fromAccountId']) ? mb_substr((string) $tx['fromAccountId'], 0, 100) : null;
        $problem = $this->mismatch($code, $tx);

        return DB::transaction(function () use ($code, $hash, $payer, $problem) {
            $code = KhqrCode::whereKey($code->id)->lockForUpdate()->firstOrFail();
            if ($code->paid_at) {
                return self::PAID;
            }

            // The same Bakong transaction can only pay one order
            $known = $hash ? Payment::where('provider', 'bakong')->whereRaw('LOWER(reference) = ?', [mb_strtolower($hash)])->first() : null;
            if (! $problem && $known && $known->order_id !== $code->order_id) {
                $problem = "Transaction {$hash} is already counted on another order.";
            }

            if ($problem) {
                $problem = mb_substr($problem . ($hash ? " Bakong transaction {$hash}." : ''), 0, 255);
                $code->update(['problem' => $problem, 'payer_account' => $payer]);
                Log::error('KHQR payment does not match its QR', ['order' => $code->order_id, 'md5' => $code->md5, 'problem' => $problem]);

                // Into the staff "payment to check" list (like "I've paid"), and never cancelled by itself
                $order = Order::whereKey($code->order_id)->lockForUpdate()->first();
                if ($order && $order->status === Order::PENDING && $order->payment_status === Order::PAYMENT_UNPAID) {
                    $order->update([
                        'payment_status'       => Order::PAYMENT_SUBMITTED,
                        'payment_submitted_at' => now(),
                        'payment_reference'    => $hash ? mb_substr($hash, 0, 100) : $order->payment_reference,
                    ]);
                }

                return self::PROBLEM;
            }

            $data = [
                'method'        => 'khqr',
                'provider'      => 'bakong',
                'reference'     => $hash,
                'payer_account' => $payer,
                'note'          => 'Bakong KHQR, confirmed automatically',
            ];
            $data += $code->currency === 'KHR'
                ? ['currency' => 'KHR', 'amount_received' => (float) $code->amount, 'exchange_rate' => (float) $code->exchange_rate]
                : ['currency' => 'USD', 'amount' => (float) $code->amount];

            // Staff may have recorded this transaction by hand already: then nothing to add
            if (! $known) {
                $this->payments->record($code->order, $data, null, Payment::SOURCE_BAKONG);
            }

            $code->update(['paid_at' => now(), 'transaction_hash' => $hash, 'payer_account' => $payer]);

            return self::PAID;
        });
    }
}
