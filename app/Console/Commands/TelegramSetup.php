<?php

namespace App\Console\Commands;

use App\Exceptions\TelegramException;
use App\Services\Telegram\TelegramClient;
use Illuminate\Console\Command;

/**
 * php artisan telegram:setup — checks the bot token, and on a public HTTPS server with
 * TELEGRAM_WEBHOOK_SECRET set, tells Telegram where to send messages (webhook).
 * Without the secret, it removes any webhook so polling works.
 */
class TelegramSetup extends Command
{
    protected $signature = 'telegram:setup';

    protected $description = 'Check the Telegram bot and set up how it receives messages';

    public function handle(TelegramClient $telegram): int
    {
        if (! $telegram->enabled()) {
            $this->error('Set TELEGRAM_BOT_TOKEN and TELEGRAM_BOT_USERNAME in .env (from @BotFather).');

            return self::FAILURE;
        }

        try {
            $me = $telegram->getMe();
            $this->info('Bot OK: @' . ($me['username'] ?? '?') . ' (' . ($me['first_name'] ?? '') . ')');
            if (strcasecmp($me['username'] ?? '', (string) config('telegram.bot_username')) !== 0) {
                $this->warn('TELEGRAM_BOT_USERNAME should be ' . ($me['username'] ?? '?'));
            }

            if ($telegram->usesWebhook()) {
                $url = rtrim((string) config('app.url'), '/') . '/api/v1/telegram/webhook/' . config('telegram.webhook_secret');
                if (! TelegramClient::isPublicUrl($url)) {
                    $this->error('A webhook needs APP_URL to be a public https address. Remove TELEGRAM_WEBHOOK_SECRET on a computer.');

                    return self::FAILURE;
                }
                $telegram->setWebhook($url, (string) config('telegram.webhook_secret'));
                $this->info('Webhook set: Telegram sends messages to this server.');
            } else {
                $telegram->deleteWebhook();
                $this->info('Polling mode: the scheduler (php artisan schedule:work) reads messages every minute.');
            }
        } catch (TelegramException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
