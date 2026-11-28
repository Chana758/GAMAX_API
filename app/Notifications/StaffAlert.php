<?php

namespace App\Notifications;

use App\Models\ContactMessage;
use App\Models\Order;
use App\Notifications\Channels\TelegramChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Telegram message to staff and admins who linked the bot: something needs them.
 * new_order (COD: call / KHQR: wait), paid (pack it), payment_check, contact.
 */
class StaffAlert extends Notification implements ShouldQueue
{
    use Queueable;

    public const NEW_ORDER = 'new_order';
    public const PAID = 'paid';
    public const PAYMENT_CHECK = 'payment_check';
    public const CONTACT = 'contact';

    public int $tries = 3;

    public function __construct(public string $event, public ?Order $order = null, public ?ContactMessage $contact = null)
    {
    }

    public function via(object $notifiable): array
    {
        return [TelegramChannel::class];
    }

    public function toTelegram(object $notifiable): array
    {
        $front = rtrim((string) config('app.frontend_url'), '/');
        $o = $this->order;
        $money = $o ? '$' . number_format((float) $o->total, 2) : '';

        [$text, $url] = match ($this->event) {
            self::NEW_ORDER => [
                $o->payment_method === 'cod'
                    ? "📞 <b>New order {$o->number}</b> · {$money} · Cash on delivery\nCall " . e($o->ship_name) . ' ' . e($o->ship_phone) . ' to confirm.'
                    : "🛒 <b>New order {$o->number}</b> · {$money} · KHQR\nWaiting for the customer's payment.",
                "{$front}/admin/orders/{$o->number}",
            ],
            self::PAID => [
                "✅ <b>Paid: {$o->number}</b> · {$money}\nConfirmed. Pack and ship it to " . e($o->ship_province) . '.',
                "{$front}/admin/orders/{$o->number}",
            ],
            self::PAYMENT_CHECK => [
                "🔎 <b>Payment to check: {$o->number}</b> · {$money}\nThe customer says they paid, or the money did not match the QR. Check the bank app.",
                "{$front}/admin/orders/{$o->number}",
            ],
            self::CONTACT => [
                "✉️ <b>Message from " . e($this->contact->name) . '</b> (' . e($this->contact->email) . ")\n\n"
                    . e(Str::limit($this->contact->message, 800)),
                "mailto:{$this->contact->email}",
            ],
            default => ['GAMMAX: ' . e($this->event), $front],
        };

        return ['text' => $text, 'button' => ['text' => $this->event === self::CONTACT ? 'Reply' : 'Open in admin', 'url' => $url]];
    }
}
