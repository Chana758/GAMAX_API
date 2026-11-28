<?php

namespace App\Console\Commands;

use App\Services\KhqrPaymentService;
use Illuminate\Console\Command;

/**
 * php artisan orders:check-khqr — scheduled every minute in routes/console.php.
 * Confirms KHQR orders paid while nobody had the payment page open
 * (the customer closed the tab, the phone went to sleep...).
 */
class CheckKhqrPayments extends Command
{
    protected $signature = 'orders:check-khqr';

    protected $description = 'Ask Bakong whether waiting KHQR orders were paid, and confirm them';

    public function handle(KhqrPaymentService $khqr): int
    {
        if (! $khqr->enabled()) {
            $this->line('Bakong is not set up (BAKONG_TOKEN / BAKONG_ACCOUNT_ID): nothing to check.');

            return self::SUCCESS;
        }

        $counts = $khqr->checkPending();
        $this->info("Paid {$counts['paid']}, waiting {$counts['unpaid']}, to check by staff {$counts['problem']}, no answer {$counts['unknown']}.");

        return self::SUCCESS;
    }
}
