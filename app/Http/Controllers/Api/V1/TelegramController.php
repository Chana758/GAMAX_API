<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Telegram\TelegramClient;
use App\Services\Telegram\TelegramLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Connect the customer's account to the shop's Telegram bot (order updates there). */
class TelegramController extends Controller
{
    public function __construct(private readonly TelegramClient $telegram, private readonly TelegramLinks $links)
    {
    }

    /**
     * GET /telegram — { enabled, connected, username, bot_username }.
     * While the customer is connecting (polling mode), this also fetches the bot's
     * new messages, so "Connected" shows a second after they press Start.
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->telegram_chat_id && $this->links->waiting($user)) {
            $this->links->poll(quick: true);
            $user->refresh();
        }

        return response()->json(['success' => true, 'data' => $this->status($user)]);
    }

    /** POST /telegram/link — { url }: open it, press Start in Telegram. */
    public function link(Request $request): JsonResponse
    {
        abort_unless($this->telegram->enabled(), Response::HTTP_NOT_FOUND, 'Telegram is not available right now.');

        return response()->json(['success' => true, 'data' => ['url' => $this->links->linkUrl($request->user())]]);
    }

    /** DELETE /telegram/link — stop the messages. */
    public function unlink(Request $request): JsonResponse
    {
        $this->links->unlink($request->user());

        return response()->json(['success' => true, 'data' => $this->status($request->user()->refresh())]);
    }

    /** POST /telegram/webhook/{secret} — Telegram calls this (webhook mode only). */
    public function webhook(Request $request, string $secret): JsonResponse
    {
        $expected = (string) config('telegram.webhook_secret');
        abort_unless(
            $expected !== '' && hash_equals($expected, $secret)
                && hash_equals($expected, (string) $request->header('X-Telegram-Bot-Api-Secret-Token')),
            Response::HTTP_NOT_FOUND
        );

        $this->links->handle($request->all());

        return response()->json(['ok' => true]);
    }

    private function status($user): array
    {
        return [
            'enabled'      => $this->telegram->enabled(),
            'connected'    => (bool) $user->telegram_chat_id,
            'username'     => $user->telegram_username,
            'connected_at' => $user->telegram_linked_at?->toIso8601String(),
            'bot_username' => config('telegram.bot_username') ?: null,
        ];
    }
}
