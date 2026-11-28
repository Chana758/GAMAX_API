<?php

namespace App\Policies;

use App\Models\Coupon;
use App\Models\User;

/** Promo codes give money away: staff can see them, only admins make or change them. */
class CouponPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('coupon.view');
    }

    public function view(User $user, Coupon $coupon): bool
    {
        return $user->can('coupon.view');
    }

    public function create(User $user): bool
    {
        return $user->can('coupon.create');
    }

    public function update(User $user, Coupon $coupon): bool
    {
        return $user->can('coupon.update');
    }

    public function delete(User $user, Coupon $coupon): bool
    {
        return $user->can('coupon.delete');
    }
}
