<?php

namespace App\Services\Telegram;

use App\Exceptions\TelegramException;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Linking a customer's account to their Telegram chat:
 * 1. "Connect Telegram" on the website -> a one-time link t.me/<bot>?start=<code> (15 minutes)
 * 2. The customer presses Start -> Telegram sends "/start <code>" to the bot
 * 3. handle() finds the code and saves the chat id on the account.
 * The bot's messages come by webhook (server) or are fetched by poll() (computer).
 */
class TelegramLinks
{
    private const CODE_MINUTES = 15;

    public function __construct(private readonly TelegramClient $telegram)
    {
    }

    public function linkUrl(User $user): string
    {
        $code = Str::random(32);
        Cache::put("telegram-link:{$code}", $user->id, now()->addMinutes(self::CODE_MINUTES));
        Cache::put("telegram-link-user:{$user->id}", $code, now()->addMinutes(self::CODE_MINUTES));

        return 'https://t.me/' . config('telegram.bot_username') . '?start=' . $code;
    }

    /** This user asked for a link in the last 15 minutes and has not pressed Start yet. */
    public function waiting(User $user): bool
    {
        return Cache::has("telegram-link-user:{$user->id}");
    }

    public function unlink(User $user): void
    {
        $user->forceFill(['telegram_chat_id' => null, 'telegram_username' => null, 'telegram_linked_at' => null])->save();
    }

    /** One update from Telegram (webhook or getUpdates). */
    public function handle(array $update): void
    {
        $message = $update['message'] ?? null;
        $chatId = $message['chat']['id'] ?? null;
        $text = trim((string) ($message['text'] ?? ''));
        if (! $chatId || ($message['chat']['type'] ?? 'private') !== 'private') {
            return;
        }

        $front = rtrim((string) config('app.frontend_url'), '/');

        if (str_starts_with($text, '/start')) {
            $code = trim(substr($text, 6));
            $userId = $code !== '' ? Cache::pull("telegram-link:{$code}") : null;
            $user = $userId ? User::find($userId) : null;

            if (! $user) {
                $this->reply($chatId, $code === ''
                    ? "Hi! I'm the " . e(config('app.name')) . " bot. To get your order updates here, sign in on our website, open <b>Settings → Notifications</b> and tap <b>Connect Telegram</b>."
                    : 'This link has expired. On our website, open <b>Settings → Notifications</b> and tap <b>Connect Telegram</b> again.');

                return;
            }

            Cache::forget("telegram-link-user:{$user->id}");
            // One chat = one account
            User::where('telegram_chat_id', (string) $chatId)->whereKeyNot($user->id)
                ->update(['telegram_chat_id' => null, 'telegram_username' => null, 'telegram_linked_at' => null]);
            $user->forceFill([
                'telegram_chat_id'   => (string) $chatId,
                'telegram_username'  => isset($message['from']['username']) ? mb_substr($message['from']['username'], 0, 64) : null,
                'telegram_linked_at' => now(),
            ])->save();

            $this->reply($chatId, '✅ Connected, ' . e($user->name) . "! You'll get your order updates here: payment, shipping and delivery.\nSend /stop to turn them off.");

            return;
        }

        $user = User::where('telegram_chat_id', (string) $chatId)->first();

        if ($text === '/stop' && $user) {
            $this->unlink($user);
            $this->reply($chatId, 'Done: no more messages. You can connect again from your account on our website.');

            return;
        }

        $email = config('shop.contact.email');
        $this->reply($chatId, 'I only send order updates. To talk to us, use the Contact page on our website'
            . ($email ? ' or email ' . e($email) : '') . '.' . ($front ? "\n{$front}/contact" : ''));
    }

    /**
     * Polling mode: fetch and handle new messages. Returns how many were handled.
     * $quick: called while a customer waits on the website (at most every 2 seconds).
     */
    public function poll(bool $quick = false): int
    {
        if (! $this->telegram->enabled() || $this->telegram->usesWebhook()) {
            return 0;
        }
        if ($quick && ! Cache::add('telegram-poll-quick', true, 2)) {
            return 0;
        }

        try {
            return Cache::lock('telegram-poll', 20)->block(3, function () {
                $offset = (int) Cache::get('telegram-offset', 0);
                $updates = $this->telegram->getUpdates($offset);
                foreach ($updates as $update) {
                    try {
                        $this->handle($update);
                    } catch (\Throwable $e) {
                        Log::warning('Telegram update failed', ['update' => $update['update_id'] ?? null, 'error' => $e->getMessage()]);
                    }
                    $offset = max($offset, (int) ($update['update_id'] ?? 0) + 1);
                }
                Cache::forever('telegram-offset', $offset);

                return count($updates);
            });
        } catch (LockTimeoutException) {
            return 0; // another poll is running
        } catch (TelegramException $e) {
            Log::warning('Telegram poll failed', ['error' => $e->getMessage()]);

            return 0;
        }
    }

    private function reply(int|string $chatId, string $html): void
    {
        try {
            $this->telegram->sendMessage($chatId, $html);
        } catch (TelegramException $e) {
            Log::warning('Telegram reply failed', ['error' => $e->getMessage()]);
        }
    }
}
