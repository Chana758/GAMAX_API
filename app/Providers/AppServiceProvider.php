<?php

namespace App\Providers;
use App\Models\Category;
use App\Models\Order;
use App\Models\User;
use App\Observers\OrderObserver;
use App\Policies\CategoryPolicy;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Gate;
class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
         Gate::policy(Category::class, CategoryPolicy::class);

        // Order emails, bell and Telegram messages (customers) and alerts (staff)
        Order::observe(OrderObserver::class);

        // The reset email opens the React page /reset-password, not a Laravel page
        ResetPassword::createUrlUsing(fn (User $user, string $token) => config('app.frontend_url')
            .'/reset-password?token='.$token.'&email='.urlencode($user->email));
    }
}
