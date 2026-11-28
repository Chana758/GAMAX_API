<?php

namespace App\Services\Telegram;

use App\Exceptions\TelegramException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** The few Telegram Bot API methods the shop uses (https://core.telegram.org/bots/api). */
class TelegramClient
{
    public function enabled(): bool
    {
        return filled(config('telegram.bot_token')) && filled(config('telegram.bot_username'));
    }

    /** Webhook mode (public HTTPS server) or polling mode (computer, or a server without webhook). */
    public function usesWebhook(): bool
    {
        return filled(config('telegram.webhook_secret'));
    }

    /**
     * Send an HTML message. $button = ['text' => ..., 'url' => ...] (only for public https links:
     * Telegram refuses buttons to localhost).
     */
    public function sendMessage(string|int $chatId, string $html, ?array $button = null): void
    {
        $body = [
            'chat_id'                  => $chatId,
            'text'                     => $html,
            'parse_mode'               => 'HTML',
            'disable_web_page_preview' => true,
        ];
        if ($button && self::isPublicUrl($button['url'] ?? '')) {
            $body['reply_markup'] = ['inline_keyboard' => [[['text' => $button['text'], 'url' => $button['url']]]]];
        }

        $this->call('sendMessage', $body);
    }

    /** New messages to the bot since $offset (polling mode). */
    public function getUpdates(int $offset): array
    {
        return (array) $this->call('getUpdates', [
            'offset'          => $offset,
            'timeout'         => 0,
            'allowed_updates' => ['message'],
        ]);
    }

    public function setWebhook(string $url, string $secret): void
    {
        $this->call('setWebhook', ['url' => $url, 'secret_token' => $secret, 'allowed_updates' => ['message']]);
    }

    public function deleteWebhook(): void
    {
        $this->call('deleteWebhook', ['drop_pending_updates' => false]);
    }

    /** Bot name and username (checks the token). */
    public function getMe(): array
    {
        return (array) $this->call('getMe', []);
    }

    public static function isPublicUrl(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);

        return str_starts_with($url, 'https://') && $host
            && ! in_array($host, ['localhost', '127.0.0.1', '::1'], true) && ! str_ends_with($host, '.test');
    }

    private function call(string $method, array $body): mixed
    {
        if (blank(config('telegram.bot_token'))) {
            throw new TelegramException('TELEGRAM_BOT_TOKEN is not set in .env.');
        }

        try {
            $response = Http::acceptJson()
                ->timeout(max((int) config('telegram.timeout', 10), 1))
                ->post('https://api.telegram.org/bot' . config('telegram.bot_token') . '/' . $method, $body);
        } catch (ConnectionException $e) {
            throw new TelegramException('Telegram: no answer.', previous: $e);
        }

        $json = $response->json();
        if ($response->successful() && ($json['ok'] ?? false)) {
            return $json['result'] ?? null;
        }

        $description = (string) ($json['description'] ?? "HTTP {$response->status()}");
        // 403: the person blocked the bot; 400 "chat not found": they never pressed Start / deleted it
        $blocked = $response->status() === 403 || str_contains(strtolower($description), 'chat not found');

        throw new TelegramException("Telegram {$method}: {$description}", $blocked);
    }
}
