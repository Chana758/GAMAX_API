<?php

namespace App\Services;

use App\Models\ContactMessage;
use App\Models\Order;
use App\Models\User;
use App\Notifications\OrderUpdate;
use App\Notifications\StaffAlert;
use App\Services\Telegram\TelegramClient;
use Illuminate\Support\Facades\Notification;

/**
 * Who hears about an order change. The customer: the bell right away, email and
 * Telegram through the queue. Staff with Telegram linked: what needs them.
 */
class OrderNotifier
{
    public function __construct(private readonly TelegramClient $telegram)
    {
    }

    public function customer(Order $order, string $event): void
    {
        $user = $order->user;

        if ($user) {
            $user->notifyNow(new OrderUpdate($order, $event, ['database']));
            $user->notify(new OrderUpdate($order, $event, ['mail', 'telegram']));

            return;
        }

        // Order without an account (e.g. made by staff): email only, if we have one
        if ($order->ship_email) {
            Notification::route('mail', $order->ship_email)->notify(new OrderUpdate($order, $event, ['mail']));
        }
    }

    public function staff(string $event, ?Order $order = null, ?ContactMessage $contact = null): void
    {
        if (! $this->telegram->enabled()) {
            return;
        }

        $staff = User::whereNotNull('telegram_chat_id')
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['admin', 'staff']))
            ->get();

        if ($staff->isNotEmpty()) {
            Notification::send($staff, new StaffAlert($event, $order, $contact));
        }
    }
}
