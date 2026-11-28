<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Notifications\OrderUpdate;
use App\Services\OrderNotifier;
use Illuminate\Console\Command;

/**
 * php artisan orders:remind-unpaid — scheduled every 15 minutes in routes/console.php.
 * KHQR orders still unpaid 3 hours before they are cancelled get one reminder.
 */
class RemindUnpaidOrders extends Command
{
    protected $signature = 'orders:remind-unpaid {--hours=3 : Remind this many hours before the deadline}';

    protected $description = 'Remind customers to pay KHQR orders that will soon be cancelled';

    public function handle(OrderNotifier $notifier): int
    {
        $hours = max((int) $this->option('hours'), 1);
        $sent = 0;

        Order::where('status', Order::PENDING)
            ->where('payment_method', '!=', 'cod')
            ->where('payment_status', Order::PAYMENT_UNPAID)
            ->whereNull('payment_reminded_at')
            ->whereBetween('payment_due_at', [now(), now()->addHours($hours)])
            ->where('created_at', '<=', now()->subHour()) // just placed: the payment page already said it
            ->orderBy('id')
            ->each(function (Order $order) use ($notifier, &$sent) {
                // Mark first: a crash after this means no reminder, never two
                $marked = Order::whereKey($order->id)->whereNull('payment_reminded_at')->update(['payment_reminded_at' => now()]);
                if ($marked) {
                    $notifier->customer($order, OrderUpdate::PAYMENT_REMINDER);
                    $sent++;
                }
            });

        $this->info("Sent {$sent} payment reminder(s).");

        return self::SUCCESS;
    }
}
