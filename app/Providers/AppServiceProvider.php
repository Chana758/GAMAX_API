<?php

namespace App\Providers;
use App\Models\Category;
use App\Models\Order;
use App\Models\User;
use App\Models\ProductVariant;
use App\Observers\OrderObserver;
use App\Observers\ProductVariantObserver;
use App\Support\ShopSettings;
use Illuminate\Support\Facades\Queue;
use App\Policies\CategoryPolicy;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\URL;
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
        // Admin > Settings over config/shop.php (not while caching the config: the file must keep the defaults)
        if (! ($this->app->runningInConsole() && in_array($_SERVER['argv'][1] ?? '', ['config:cache', 'optimize'], true))) {
            ShopSettings::apply();
        }
        // A queue worker runs for hours: take the latest settings before each job
        Queue::before(fn () => ShopSettings::apply());

         Gate::policy(Category::class, CategoryPolicy::class);

        // Order emails, bell and Telegram messages (customers) and alerts (staff)
        Order::observe(OrderObserver::class);

        // Back-in-stock emails when staff restock a product option
        ProductVariant::observe(ProductVariantObserver::class);

        // The reset email opens the React page /reset-password, not a Laravel page
        ResetPassword::createUrlUsing(fn (User $user, string $token) => config('app.frontend_url')
            .'/reset-password?token='.$token.'&email='.urlencode($user->email));

        // The "confirm your email" link opens the React page /verify-email/{id}/{hash}?expires&signature,
        // which sends the same values to GET /api/v1/auth/verify-email/... (signed, valid 24 hours)
        VerifyEmail::createUrlUsing(function (User $user) {
            $hash = sha1($user->getEmailForVerification());
            $api = URL::temporarySignedRoute('verification.verify', now()->addHours(24), [
                'id'   => $user->getKey(),
                'hash' => $hash,
            ], absolute: false);

            return rtrim((string) config('app.frontend_url'), '/')
                .'/verify-email/'.$user->getKey().'/'.$hash.'?'.parse_url($api, PHP_URL_QUERY);
        });
    }
}
