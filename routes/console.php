
<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Remove orphan uploads every night at 03:00
Schedule::command('images:cleanup-orphans')->dailyAt('03:00');

// Bakong KHQR: confirm orders paid while the payment page was closed
Schedule::command('orders:check-khqr')->everyMinute()->withoutOverlapping();

// KHQR orders not paid in time are cancelled and their stock goes back (Bakong is asked one last time)
Schedule::command('orders:cancel-unpaid')->everyFifteenMinutes()->withoutOverlapping();
