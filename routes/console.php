
<?php

use App\Models\Activity;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Remove orphan uploads every night at 03:00
Schedule::command('images:cleanup-orphans')->dailyAt('03:00');

// Activity log keeps one year
Schedule::command('model:prune', ['--model' => [Activity::class]])->dailyAt('03:30');

// Bakong KHQR: confirm orders paid while the payment page was closed
Schedule::command('orders:check-khqr')->everyMinute()->withoutOverlapping();

// KHQR orders not paid in time are cancelled and their stock goes back (Bakong is asked one last time)
Schedule::command('orders:cancel-unpaid')->everyFifteenMinutes()->withoutOverlapping();

// "Pay soon or the order is cancelled": one reminder 3 hours before the deadline
Schedule::command('orders:remind-unpaid')->everyFifteenMinutes()->withoutOverlapping();

// Telegram bot without a webhook: read customers pressing Start
Schedule::command('telegram:poll')->everyMinute()->withoutOverlapping()
    ->when(fn () => filled(config('telegram.bot_token')) && blank(config('telegram.webhook_secret')));

// Back-in-stock emails (they also go out at once when staff restock; this catches anything missed)
Schedule::command('stock-alerts:send')->everyTenMinutes()->withoutOverlapping();
