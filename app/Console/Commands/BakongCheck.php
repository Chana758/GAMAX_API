<?php

namespace App\Console\Commands;

use App\Exceptions\BakongException;
use App\Exceptions\BakongForbidden;
use App\Models\KhqrCode;
use App\Services\BakongClient;
use Illuminate\Console\Command;

/**
 * php artisan bakong:check — run it after setting .env and on the real server.
 * Checks the settings, when the token expires, the receiving account and whether
 * Bakong accepts requests from this server (token + Cambodian IP). Never prints the token.
 *
 * php artisan bakong:check --order=GMX-261128-7KQ2 — what Bakong says about that
 * order's QRs (after a test payment). Uses 1 request.
 */
class BakongCheck extends Command
{
    protected $signature = 'bakong:check {--order= : Order number: ask Bakong about its QRs}';

    protected $description = 'Check the Bakong KHQR settings, token and connection';

    public function handle(BakongClient $bakong): int
    {
        $limit = (int) config('bakong.daily_limit', 100);
        $this->line('Server: ' . config('bakong.base_url'));
        $this->line("Requests in the last 24 hours: {$bakong->callsLast24Hours()} of {$limit}");

        if ($this->option('order')) {
            return $this->checkOrder($bakong, (string) $this->option('order'));
        }

        $ok = true;
        if (blank(config('bakong.token'))) {
            $this->error('BAKONG_TOKEN is missing in .env');
            $ok = false;
        } else {
            $expires = $bakong->tokenExpiresAt();
            if ($expires === null) {
                $this->warn('Token set, but its expiry date can\'t be read.');
            } elseif ($expires->isPast()) {
                $this->error('Token EXPIRED on ' . $expires->toDateString() . ': renew it on api-bakong.nbc.gov.kh');
                $ok = false;
            } else {
                $days = (int) now()->diffInDays($expires);
                $line = 'Token valid until ' . $expires->toDateString() . " ({$days} days left)";
                $days < 14 ? $this->warn($line . ': renew it soon.') : $this->info($line);
            }
        }

        $account = trim((string) config('bakong.account_id'));
        if ($account === '') {
            $this->error('BAKONG_ACCOUNT_ID is missing in .env (the ID in your shop\'s KHQR, e.g. name@aclb or khqr@aclb)');
            $ok = false;
        } else {
            $this->line('Receiving account: ' . $account
                . (config('bakong.account_info') ? ' / account ' . config('bakong.account_info') : '')
                . (config('bakong.acquiring_bank') ? ' / ' . config('bakong.acquiring_bank') : '')
                . ' · currencies: ' . implode(', ', (array) config('bakong.currencies')));
        }

        if (! $ok) {
            return self::FAILURE;
        }

        $this->line('This check uses 3 requests.');

        try {
            // A made-up MD5: "not found" proves the token and this server's IP are accepted
            $bakong->transactionByMd5(md5('gammax-connection-test-' . now()->timestamp), priority: true);
            $this->info('Bakong accepts requests from this server.');

            // Several QRs in one request: some tokens may not use it (the shop then asks one QR at a time)
            try {
                $bakong->transactionsByMd5List([md5('gammax-list-test-a-' . now()->timestamp), md5('gammax-list-test-b-' . now()->timestamp)], priority: true);
                $this->info('Bakong accepts the MD5 list (several QRs in one request).');
            } catch (BakongForbidden) {
                $this->warn('Bakong refuses the MD5 list for this token (HTTP 403): the shop checks each QR on its own instead.');
            }

            if ($bakong->accountExists($account)) {
                $this->info("Account {$account} exists.");
            } else {
                $this->error("Account {$account} was NOT found in Bakong: check BAKONG_ACCOUNT_ID.");
                $ok = false;
            }
        } catch (BakongException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($ok) {
            $this->line('Next: place a small KHQR order on the site, pay it from a bank app, and watch the page confirm.');
            $this->line('Not confirmed? php artisan bakong:check --order=<order number>');
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    /** Ask Bakong about the QRs of one order (one request) and show the answer. */
    private function checkOrder(BakongClient $bakong, string $number): int
    {
        $codes = KhqrCode::whereHas('order', fn ($q) => $q->where('number', $number))
            ->latest('id')
            ->limit(BakongClient::BATCH_SIZE)
            ->get();
        if ($codes->isEmpty()) {
            $this->error("No Bakong QR for order {$number}.");

            return self::FAILURE;
        }

        try {
            try {
                $found = $codes->count() === 1
                    ? [$codes->first()->md5 => $bakong->transactionByMd5($codes->first()->md5, priority: true)]
                    : $bakong->transactionsByMd5List($codes->pluck('md5')->all(), priority: true);
            } catch (BakongForbidden $e) {
                if ($codes->count() === 1) {
                    throw $e;
                }
                $this->warn('Bakong refused the MD5 list: asking each QR on its own (' . $codes->count() . ' requests).');
                $found = $codes->mapWithKeys(fn ($c) => [$c->md5 => $bakong->transactionByMd5($c->md5, priority: true)])->all();
            }
        } catch (BakongException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($codes as $code) {
            $tx = $found[$code->md5] ?? null;
            $label = "QR #{$code->id} {$code->amount} {$code->currency} (made {$code->created_at->timezone(config('shop.timezone', 'Asia/Phnom_Penh'))->format('H:i')})";
            if ($tx === null) {
                $this->line("{$label}: not paid");
                continue;
            }

            $state = $code->paid_at ? 'recorded on the order'
                : ($code->problem ? "problem: {$code->problem}" : 'not recorded yet: the payment page or the scheduler will do it');
            $this->info("{$label}: PAID " . ($tx['amount'] ?? '?') . ' ' . ($tx['currency'] ?? '')
                . ' from ' . ($tx['fromAccountId'] ?? '?') . ' to ' . ($tx['toAccountId'] ?? '?') . " ({$state})");
        }

        return self::SUCCESS;
    }
}
