<?php

namespace App\Policies;

use App\Models\Banner;
use App\Models\User;

class BannerPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('banner.view');
    }

    public function view(User $user, Banner $banner): bool
    {
        return $user->can('banner.view');
    }

    public function create(User $user): bool
    {
        return $user->can('banner.create');
    }

    public function update(User $user, Banner $banner): bool
    {
        return $user->can('banner.update');
    }

    public function delete(User $user, Banner $banner): bool
    {
        return $user->can('banner.delete');
    }
}
