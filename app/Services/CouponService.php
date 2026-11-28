<?php

namespace App\Services;

use App\Models\Coupon;
use App\Models\Order;
use App\Models\User;
use App\Support\ShopRules;
use Illuminate\Validation\ValidationException;

/**
 * Checks a promo code typed at checkout. Every refusal is a 422 on "coupon_code"
 * with a message for the customer. Called again when the order is placed, with the
 * coupon row locked, so "only 1 use" can't be used twice at the same moment.
 */
class CouponService
{
    public function resolve(string $code, User $user, int $itemsCents, bool $lock = false): Coupon
    {
        $code = Coupon::normalize($code);
        $query = Coupon::where('code', $code);
        $coupon = ($lock ? $query->lockForUpdate() : $query)->first();

        if (! $coupon || ! $coupon->is_active) {
            $this->refuse('This code is not valid.');
        }
        if ($coupon->starts_at?->isFuture()) {
            $this->refuse('This code can be used from ' . $coupon->starts_at->copy()->timezone(config('shop.timezone', 'Asia/Phnom_Penh'))->format('j M Y, H:i') . '.');
        }
        if ($coupon->ends_at !== null && ! $coupon->ends_at->isFuture()) {
            $this->refuse('This code has expired.');
        }
        if ($coupon->min_subtotal !== null && $itemsCents < ShopRules::cents($coupon->min_subtotal)) {
            $this->refuse('Spend at least $' . number_format((float) $coupon->min_subtotal, 2) . ' on items to use this code.');
        }

        $uses = $coupon->orders()->where('status', '!=', Order::CANCELLED);
        if ($coupon->usage_limit !== null && (clone $uses)->count() >= $coupon->usage_limit) {
            $this->refuse('This code has been fully used.');
        }
        if ($coupon->per_customer_limit !== null && (clone $uses)->where('user_id', $user->id)->count() >= $coupon->per_customer_limit) {
            $this->refuse('You have already used this code.');
        }

        return $coupon;
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['coupon_code' => $message]);
    }
}
