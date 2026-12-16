<?php

namespace App\Services;

use App\Models\Address;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\User;
use App\Support\ShopRules;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Checkout and order life cycle. All money is calculated here from the database,
 * never taken from the browser.
 */
class OrderService
{
    public function __construct(
        private readonly OrderPaymentService $payments,
        private readonly KhqrPaymentService $khqr,
        private readonly CouponService $coupons,
    ) {
    }

    /** Totals for the checkout review step. Saves nothing. */
    public function quote(User $user, array $data): array
    {
        $address = $this->customerAddress($user, $data['address_id']);
        $lines = $this->mergeLines($data['items']);
        $variants = $this->loadVariants(array_keys($lines), lock: false);

        return $this->price($lines, $variants, $address, $data['payment_method'], $user, $data['coupon_code'] ?? null);
    }

    /**
     * Create the order. Stock is taken in the same transaction, with the variant rows
     * locked, so two customers can never buy the last unit twice.
     */
    public function place(User $user, array $data): Order
    {
        $address = $this->customerAddress($user, $data['address_id']);
        $lines = $this->mergeLines($data['items']);

        return DB::transaction(function () use ($user, $data, $address, $lines) {
            $variants = $this->loadVariants(array_keys($lines), lock: true);
            // The coupon row is locked too: "1 use only" can't be used by two orders at once
            $quote = $this->price($lines, $variants, $address, $data['payment_method'], $user, $data['coupon_code'] ?? null, lock: true);

            // The customer saw a different total (price or fee changed meanwhile): show the new one first
            if (isset($data['expected_total']) && ShopRules::cents($data['expected_total']) !== ShopRules::cents($quote['total'])) {
                throw new HttpResponseException(response()->json([
                    'success' => false,
                    'code'    => 'price_changed',
                    'message' => 'Some prices or fees changed since you opened checkout. Please check the new total.',
                    'data'    => $quote,
                ], Response::HTTP_CONFLICT));
            }

            foreach ($lines as $variantId => $quantity) {
                $taken = ProductVariant::whereKey($variantId)
                    ->where('stock_quantity', '>=', $quantity)
                    ->decrement('stock_quantity', $quantity);

                if ($taken === 0) { // only possible without row locks (SQLite)
                    throw ValidationException::withMessages(['items' => 'An item just sold out. Please review your cart.']);
                }
            }
            ProductVariant::whereKey(array_keys($lines))->where('stock_quantity', '<=', 0)->update(['in_stock' => false]);
            $this->alertLowStock(array_keys($lines));

            $isCod = $data['payment_method'] === 'cod';

            $order = Order::create([
                'number'         => Order::newNumber(),
                'user_id'        => $user->id,
                // COD: the shop calls first. KHQR: waits for the customer's payment.
                'status'         => $isCod ? Order::PENDING_CONFIRMATION : Order::PENDING,
                'payment_method' => $data['payment_method'],
                'payment_status' => Order::PAYMENT_UNPAID,
                'ship_name'      => $address->full_name,
                'ship_phone'     => $address->phone,
                'ship_email'     => $address->email ?? $user->email,
                'ship_province'  => $address->province,
                'ship_address'   => $address->address,
                'ship_latitude'  => $address->latitude,
                'ship_longitude' => $address->longitude,
                'note'           => $data['note'] ?? null,
                'subtotal'       => $quote['subtotal'],
                'discount'       => $quote['discount'],
                'coupon_id'      => $quote['coupon']['id'] ?? null,
                'coupon_code'    => $quote['coupon']['code'] ?? null,
                'shipping_fee'   => $quote['shipping_fee'],
                'cod_fee'        => $quote['cod_fee'],
                'total'          => $quote['total'],
                'payment_amount'   => $quote['payment_amount'],
                'payment_currency' => $quote['payment_currency'],
                'payment_exchange_rate' => $quote['payment_exchange_rate'],
                'payment_due_at'   => $isCod ? null : now()->addHours(ShopRules::payWithinHours()),
            ]);

            foreach ($quote['items'] as $line) {
                $variant = $variants[$line['variant_id']];
                $order->items()->create([
                    'product_id'         => $variant->product_id,
                    'product_variant_id' => $variant->id,
                    'product_name'       => $variant->product->name,
                    'variant_title'      => $variant->title,
                    'sku'                => $variant->sku,
                    'config'             => $variant->config,
                    'image'              => $variant->product->image,
                    'unit_price'         => $line['unit_price'],
                    'quantity'           => $line['quantity'],
                    'line_total'         => $line['line_total'],
                ]);
            }

            return $order->load('items.product:id,slug');
        });
    }

    public function cancelByCustomer(Order $order, ?string $reason): Order
    {
        // Outside the lock: paid a moment ago but not seen yet? Then it is recorded first
        $this->khqr->checkBeforeCancel($order);

        return DB::transaction(function () use ($order, $reason) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if (! $order->canBeCancelledByCustomer()) {
                if ($order->payment_status !== Order::PAYMENT_UNPAID && $order->status !== Order::CANCELLED) {
                    throw ValidationException::withMessages([
                        'status' => 'We received a payment for this order. Please contact us to cancel it and get your money back.',
                    ]);
                }

                throw ValidationException::withMessages([
                    'status' => 'This order has already shipped or was cancelled. Please contact us for help.',
                ]);
            }

            $this->restock($order);
            $order->update([
                'status'        => Order::CANCELLED,
                'cancelled_at'  => now(),
                'cancelled_by'  => 'customer',
                'cancel_reason' => $reason,
            ]);

            return $order->load('items.product:id,slug');
        });
    }

    /** Customer tapped "I've paid" on a KHQR order. Staff still check the bank app. */
    public function reportPayment(Order $order, ?string $reference): Order
    {
        return DB::transaction(function () use ($order, $reference) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            $waiting = $order->payment_method !== 'cod'
                && $order->status === Order::PENDING
                && in_array($order->payment_status, [Order::PAYMENT_UNPAID, Order::PAYMENT_SUBMITTED], true);

            if (! $waiting) {
                throw ValidationException::withMessages([
                    'payment' => 'This order is not waiting for a payment. Please contact us if you have paid.',
                ]);
            }

            $order->update([
                'payment_status'       => Order::PAYMENT_SUBMITTED,
                'payment_submitted_at' => $order->payment_submitted_at ?? now(),
                'payment_reference'    => $reference ?: $order->payment_reference,
            ]);

            return $order->load('items.product:id,slug');
        });
    }

    /**
     * KHQR orders not paid before their deadline are cancelled and their stock goes back.
     * Orders where the customer tapped "I've paid" are left for staff to check.
     * Runs every 15 minutes (routes/console.php). Returns how many were cancelled.
     */
    public function cancelOverdueUnpaid(): int
    {
        $cancelled = 0;

        $ids = Order::where('status', Order::PENDING)
            ->where('payment_status', Order::PAYMENT_UNPAID)
            ->where('payment_due_at', '<', now())
            ->orderBy('id')
            ->pluck('id');

        // Ask Bakong one last time (one request for all, outside the locks). Paid, or no answer: keep
        $keep = array_flip($this->khqr->ordersToKeep($ids->all()));

        foreach ($ids as $id) {
            if (isset($keep[$id])) {
                continue;
            }

            DB::transaction(function () use ($id, &$cancelled) {
                $order = Order::whereKey($id)->lockForUpdate()->first();

                // Paid or reported meanwhile: leave it
                if (! $order || $order->status !== Order::PENDING || $order->payment_status !== Order::PAYMENT_UNPAID) {
                    return;
                }

                $this->restock($order);
                $order->update([
                    'status'        => Order::CANCELLED,
                    'cancelled_at'  => now(),
                    'cancelled_by'  => 'system',
                    'cancel_reason' => 'Not paid in time.',
                ]);
                $cancelled++;
            });
        }

        return $cancelled;
    }

    /**
     * Staff: change status, tracking number or the internal note.
     * Money is never set by hand here: it becomes a payment row (OrderPaymentService).
     */
    public function updateByStaff(Order $order, array $data, ?User $staff = null): Order
    {
        return DB::transaction(function () use ($order, $data, $staff) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $changes = array_intersect_key($data, array_flip(['tracking_number', 'admin_note']));

            // Contact / address corrections (e.g. after the confirmation call), only before shipping
            $contact = array_intersect_key($data, array_flip(['ship_name', 'ship_phone', 'ship_email', 'ship_address']));
            if ($contact) {
                if (in_array($order->status, [Order::SHIPPED, Order::DELIVERED, Order::CANCELLED], true)) {
                    throw ValidationException::withMessages([
                        'ship_address' => "The customer's details can't change once the order is {$order->status}.",
                    ]);
                }
                $changes += $contact;
            }
            $collect = null; // payment to add for the balance, after the status change

            $to = $data['status'] ?? $order->status;

            if ($to !== $order->status) {
                if (! $order->canMoveTo($to)) {
                    throw ValidationException::withMessages([
                        'status' => "A {$order->status} order can't be changed to {$to}.",
                    ]);
                }

                $changes['status'] = $to;
                $now = now();

                if ($to === Order::CONFIRMED) {
                    $changes['confirmed_at'] = $now;
                    // Confirming a KHQR order waiting for its money means staff saw the money arrive
                    if ($order->status === Order::PENDING && $order->payment_method !== 'cod') {
                        $collect = ['method' => $order->payment_method, 'note' => 'Payment confirmed by staff']
                            + $this->khqrMoneyDue($order);
                    }
                }
                if ($to === Order::SHIPPED) {
                    $changes['confirmed_at'] = $order->confirmed_at ?? $now;
                    $changes['shipped_at'] = $now;
                }
                if ($to === Order::DELIVERED) {
                    $changes['delivered_at'] = $now;
                    // COD: the courier collected the money
                    if ($order->payment_method === 'cod') {
                        $collect = ['method' => 'cod', 'note' => 'Collected on delivery'];
                    }
                }
                if ($to === Order::CANCELLED) {
                    $this->restock($order);
                    $changes['cancelled_at'] = $now;
                    $changes['cancelled_by'] = 'staff';
                    $changes['cancel_reason'] = $data['cancel_reason'] ?? null;
                }
            }

            $order->update($changes);

            // Record the money still due (nothing if it was already recorded, e.g. paid at the counter)
            if ($collect && $order->balanceDue() > 0) {
                $this->payments->addWithinLock($order, $collect + ['currency' => 'USD', 'amount' => $order->balanceDue()], $staff);
            }

            return $order->load(['items.product:id,slug', 'user:id,name,email,phone', 'payments.recorder:id,name']);
        });
    }

    /**
     * A KHQR order asked in riel is paid in riel: record the riel amount and the rate
     * the customer was given (the full amount if nothing was paid yet). Empty for USD.
     */
    private function khqrMoneyDue(Order $order): array
    {
        if ($order->payment_currency !== 'KHR') {
            return [];
        }

        $rate = (float) ($order->payment_exchange_rate ?: ShopRules::khrPerUsd());
        $nothingPaidYet = (float) $order->amount_paid <= 0 && $order->payment_amount;
        $riel = $nothingPaidYet
            ? (float) $order->payment_amount                         // exactly what the customer was asked
            : ceil($order->balanceDue() * $rate / 100) * 100;        // the rest, rounded up to 100 riel

        return ['currency' => 'KHR', 'amount_received' => $riel, 'exchange_rate' => $rate];
    }

    /** Telegram to staff when an order leaves few units of an option (after the order is saved). */
    private function alertLowStock(array $variantIds): void
    {
        $level = (int) config('shop.low_stock_at', 3);
        if ($level <= 0) {
            return;
        }

        DB::afterCommit(function () use ($variantIds, $level) {
            $low = ProductVariant::with('product:id,name')
                ->whereKey($variantIds)
                ->where('stock_quantity', '<=', $level)
                ->get();

            if ($low->isEmpty()) {
                return;
            }

            $lines = $low->map(fn ($v) => ($v->stock_quantity <= 0 ? '❌ Sold out: ' : "⚠️ {$v->stock_quantity} left: ")
                .($v->title ?: $v->product?->name))->implode("\n");

            app(OrderNotifier::class)->staff(\App\Notifications\StaffAlert::LOW_STOCK, data: ['lines' => $lines]);
        });
    }

    /** Put the units of a cancelled order back on the shelf. */
    private function restock(Order $order): void
    {
        $ids = [];
        foreach ($order->items()->get() as $item) {
            ProductVariant::whereKey($item->product_variant_id)
                ->increment('stock_quantity', $item->quantity, ['in_stock' => true]);
            $ids[] = $item->product_variant_id;
        }

        // People waiting for these options hear that they are back (after the cancel is saved)
        DB::afterCommit(fn () => app(StockAlertService::class)->sendAvailable($ids));
    }

    private function customerAddress(User $user, $addressId): Address
    {
        $address = $user->addresses()->find($addressId);

        if (! $address) {
            throw ValidationException::withMessages(['address_id' => 'Please choose one of your saved addresses.']);
        }
        if (! ShopRules::hasProvince($address->province)) {
            throw ValidationException::withMessages([
                'address_id' => 'We no longer deliver to the province in this address. Please edit it or choose another one.',
            ]);
        }

        return $address;
    }

    /** [variant_id => quantity], the same option sent twice is added up. */
    private function mergeLines(array $items): array
    {
        $lines = [];
        foreach ($items as $item) {
            $id = (int) $item['variant_id'];
            $lines[$id] = ($lines[$id] ?? 0) + (int) $item['quantity'];
        }

        $max = ShopRules::maxQuantityPerItem();
        foreach ($lines as $quantity) {
            if ($quantity > $max) {
                throw ValidationException::withMessages(['items' => "You can order at most {$max} of each item."]);
            }
        }

        return $lines;
    }

    /** Variants keyed by id. Locked rows are taken in id order so two checkouts can't deadlock. */
    private function loadVariants(array $ids, bool $lock): Collection
    {
        $query = ProductVariant::with('product:id,name,image,is_active')->whereKey($ids)->orderBy('id');

        return ($lock ? $query->lockForUpdate() : $query)->get()->keyBy('id');
    }

    private function price(
        array $lines,
        Collection $variants,
        Address $address,
        string $paymentMethod,
        User $user,
        ?string $couponCode = null,
        bool $lock = false,
    ): array {
        $errors = [];
        $items = [];
        $itemsCents = 0;

        foreach ($lines as $variantId => $quantity) {
            $variant = $variants->get($variantId);

            if (! $variant || ! $variant->is_active || ! $variant->product?->is_active) {
                $name = $variant?->title ?? "Item #{$variantId}";
                $errors["items.{$variantId}"] = "\"{$name}\" is no longer available. Please remove it from your cart.";
                continue;
            }
            if ($variant->stock_quantity < $quantity) {
                $errors["items.{$variantId}"] = $variant->stock_quantity === 0
                    ? "\"{$variant->title}\" is sold out. Please remove it from your cart."
                    : "Only {$variant->stock_quantity} left of \"{$variant->title}\". Please lower the quantity.";
                continue;
            }

            $unitCents = ShopRules::cents($variant->price);
            $itemsCents += $unitCents * $quantity;
            $items[] = [
                'variant_id' => $variant->id,
                'product_id' => $variant->product_id,
                'title'      => $variant->title,
                'unit_price' => ShopRules::dollars($unitCents),
                'quantity'   => $quantity,
                'line_total' => ShopRules::dollars($unitCents * $quantity),
                'stock_left' => $variant->stock_quantity,
            ];
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $province = $address->province;
        if ($paymentMethod === 'cod' && ! ShopRules::codAllowed($province)) {
            throw ValidationException::withMessages(['payment_method' => "Cash on Delivery is not available in {$province}."]);
        }

        $coupon = filled($couponCode) ? $this->coupons->resolve($couponCode, $user, $itemsCents, $lock) : null;
        $discountCents = $coupon?->discountCents($itemsCents) ?? 0;
        $shippingCents = $coupon?->free_shipping ? 0 : ShopRules::shippingFeeCents($itemsCents - $discountCents, $province, $paymentMethod);
        $codCents = ShopRules::codFeeCents($paymentMethod, $province);
        $totalCents = $itemsCents - $discountCents + $shippingCents + $codCents;

        // A free order would need a different flow (nothing to pay, nothing to check)
        if ($coupon && $totalCents <= 0) {
            throw ValidationException::withMessages(['coupon_code' => "This code can't make the order free."]);
        }

        $codMax = ShopRules::codMaxTotalCents();
        if ($paymentMethod === 'cod' && $codMax !== null && $totalCents > $codMax) {
            throw ValidationException::withMessages([
                'payment_method' => 'Cash on Delivery is available for orders up to $' . number_format($codMax / 100, 2) . '.',
            ]);
        }

        // KHQR: what the customer types in the bank app, and the riel rate used (if any)
        [$payAmount, $payCurrency, $payRate] = $paymentMethod === 'cod' ? [null, null, null] : ShopRules::khqrAmount($totalCents);

        return [
            'items'            => $items,
            'payment_method'   => $paymentMethod,
            'payment_amount'   => $payAmount,
            'payment_currency' => $payCurrency,
            'payment_exchange_rate' => $payRate,
            'province'       => $province,
            'delivery_days'  => ShopRules::zone($province)['delivery_days'],
            'subtotal'       => ShopRules::dollars($itemsCents),
            'discount'       => ShopRules::dollars($discountCents),
            'coupon'         => $coupon ? [
                'id'            => $coupon->id,
                'code'          => $coupon->code,
                'label'         => $coupon->label(),
                'free_shipping' => $coupon->free_shipping,
            ] : null,
            'shipping_fee'   => ShopRules::dollars($shippingCents),
            'cod_fee'        => ShopRules::dollars($codCents),
            'total'          => ShopRules::dollars($totalCents),
        ];
    }
}