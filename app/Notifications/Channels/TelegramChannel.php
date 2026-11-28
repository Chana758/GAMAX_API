<?php

namespace App\Notifications\Channels;

use App\Exceptions\TelegramException;
use App\Models\User;
use App\Services\Telegram\TelegramClient;
use Illuminate\Notifications\Notification;

/**
 * Sends $notification->toTelegram($user) = ['text' => html, 'button' => ['text', 'url']|null]
 * to the user's linked chat. A person who blocked the bot is unlinked (no more retries).
 */
class TelegramChannel
{
    public function __construct(private readonly TelegramClient $telegram)
    {
    }

    public function send(object $notifiable, Notification $notification): void
    {
        $chatId = $notifiable instanceof User ? $notifiable->telegram_chat_id : null;
        if (! $chatId || ! $this->telegram->enabled() || ! method_exists($notification, 'toTelegram')) {
            return;
        }

        $message = $notification->toTelegram($notifiable);

        try {
            $this->telegram->sendMessage($chatId, $message['text'], $message['button'] ?? null);
        } catch (TelegramException $e) {
            if ($e->blocked) {
                $notifiable->forceFill(['telegram_chat_id' => null, 'telegram_username' => null, 'telegram_linked_at' => null])->save();

                return;
            }
            throw $e; // the queue tries again later
        }
    }
}
