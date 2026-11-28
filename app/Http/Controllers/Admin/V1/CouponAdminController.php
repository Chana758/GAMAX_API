<?php

namespace App\Http\Controllers\Admin\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CouponRequest;
use App\Http\Resources\CouponResource;
use App\Models\Coupon;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/** /api/v1/admin/coupons: promo codes (view: staff and admins; change: admins). */
class CouponAdminController extends Controller
{
    /** Newest first, with how many orders used each one. */
    public function index(): JsonResponse
    {
        $this->authorize('viewAny', Coupon::class);

        return response()->json([
            'success' => true,
            'data'    => CouponResource::collection(Coupon::query()->withUses()->latest('id')->get()),
        ]);
    }

    public function store(CouponRequest $request): JsonResponse
    {
        $this->authorize('create', Coupon::class);

        $coupon = Coupon::create($request->couponData());

        return response()->json([
            'success' => true,
            'message' => 'Coupon created.',
            'data'    => new CouponResource($coupon->fresh()),
        ], Response::HTTP_CREATED);
    }

    public function show(Coupon $coupon): JsonResponse
    {
        $this->authorize('view', $coupon);

        return response()->json(['success' => true, 'data' => new CouponResource($coupon)]);
    }

    public function update(CouponRequest $request, Coupon $coupon): JsonResponse
    {
        $this->authorize('update', $coupon);

        $coupon->update($request->couponData());

        return response()->json([
            'success' => true,
            'message' => 'Coupon updated.',
            'data'    => new CouponResource($coupon->fresh()),
        ]);
    }

    /** A code already used on orders is kept for the records: turn it off instead. */
    public function destroy(Coupon $coupon): JsonResponse
    {
        $this->authorize('delete', $coupon);

        if ($coupon->orders()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'This code was used on orders, so it is kept for the records. Turn it off instead.',
            ], Response::HTTP_CONFLICT);
        }

        $coupon->delete();

        return response()->json(['success' => true, 'message' => 'Coupon deleted.']);
    }
}
