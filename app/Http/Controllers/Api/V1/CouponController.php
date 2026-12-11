<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Coupon;
use Illuminate\Http\JsonResponse;

class CouponController extends Controller
{
    /** The newest usable code marked "show on home", or null. */
    public function promo(): JsonResponse
    {
        $coupon = Coupon::query()
            ->withUses()
            ->where('show_on_home', true)
            ->latest('id')
            ->get()
            ->first(fn (Coupon $c) => $c->status() === Coupon::STATUS_ACTIVE);

        return response()->json([
            'success' => true,
            'data'    => $coupon ? [
                'code'         => $coupon->code,
                'label'        => $coupon->label(),
                'min_subtotal' => $coupon->min_subtotal !== null ? (float) $coupon->min_subtotal : null,
                'ends_at'      => $coupon->ends_at?->toIso8601String(),
            ] : null,
        ]);
    }
}