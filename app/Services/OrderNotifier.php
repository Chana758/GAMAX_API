<?php

namespace App\Services;

use App\Models\ContactMessage;
use App\Models\Order;
use App\Models\ProductQuestion;
use App\Models\User;
use App\Notifications\OrderUpdate;
use App\Notifications\StaffAlert;
use App\Notifications\Channels\TelegramChannel;
use App\Services\Telegram\TelegramClient;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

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

        if ($order->ship_email) {
            Notification::route('mail', $order->ship_email)
                ->notify(new OrderUpdate($order, $event, ['mail']));
        }
    }

    public function staffQuestion(ProductQuestion $question): void
    {
        $this->staff(StaffAlert::QUESTION, data: [
            'product'  => $question->product?->name ?? 'a product',
            'question' => $question->question,
        ]);
    }

    public function staff(
        string $event,
        ?Order $order = null,
        ?ContactMessage $contact = null,
        array $data = []
    ): void {
        $staffUsers = User::where('is_active', true)
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['admin', 'staff']))
            ->get();

        // Optional fallback: explicit staff IDs from config (SHOP_STAFF_IDS=5,6).
        // Empty by default, so customers can never receive staff alerts by accident.
        if ($staffUsers->isEmpty()) {
            $fallbackIds = (array) config('shop.staff_ids', []);

            if ($fallbackIds !== []) {
                $staffUsers = User::where('is_active', true)
                    ->whereIn('id', $fallbackIds)
                    ->get();
            }
        }

        if ($staffUsers->isEmpty()) {
            return;
        }

        // 1. Admin Bell database notification
        try {
            Notification::sendNow(
                $staffUsers,
                new StaffAlert($event, $order, $contact, $data),
                ['database']
            );
        } catch (\Throwable $e) {
            Log::warning('Staff database alert failed', [
                'event' => $event,
                'order' => $order?->number,
                'error' => $e->getMessage(),
            ]);
        }

        // 2. Telegram notification for linked staff only
        if (! $this->telegram->enabled()) {
            return;
        }

        $telegramStaff = $staffUsers->filter(
            fn (User $u) => ! empty($u->telegram_chat_id)
        );

        if ($telegramStaff->isNotEmpty()) {
            try {
                Notification::sendNow(
                    $telegramStaff,
                    new StaffAlert($event, $order, $contact, $data),
                    [TelegramChannel::class]
                );
            } catch (\Throwable $e) {
                Log::warning('Staff Telegram alert failed', [
                    'event' => $event,
                    'order' => $order?->number,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}