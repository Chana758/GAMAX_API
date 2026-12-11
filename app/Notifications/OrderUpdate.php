<?php

namespace App\Notifications;

use App\Models\Order;
use App\Models\User;
use App\Notifications\Channels\TelegramChannel;
use App\Support\ShopRules;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the customer what happened to their order: placed, paid/confirmed, shipped,
 * delivered, cancelled, or "pay soon or it is cancelled". The same words go to the
 * email, the bell on the website (database) and Telegram.
 *
 * Sent by OrderNotifier: the bell right away, email and Telegram through the queue
 * (a slow mail server never slows down checkout; failed sends are tried again).
 */
class OrderUpdate extends Notification implements ShouldQueue
{
    use Queueable;

    public const PLACED = 'placed';
    public const CONFIRMED = 'confirmed';
    public const SHIPPED = 'shipped';
    public const DELIVERED = 'delivered';
    public const CANCELLED = 'cancelled';
    public const PAYMENT_REMINDER = 'payment_reminder';

    public int $tries = 3;

    /** @param  string[]  $channels  which of mail / database / telegram to use */
    public function __construct(
        public Order $order,
        public string $event,
        public array $channels = ['mail', 'database', 'telegram'],
    ) {
    }

    public function backoff(): array
    {
        return [60, 300];
    }

    public function via(object $notifiable): array
    {
        $via = [];
        if (in_array('database', $this->channels, true) && $notifiable instanceof User) {
            $via[] = 'database';
        }
        if (in_array('mail', $this->channels, true) && filled($notifiable->routeNotificationFor('mail', $this))) {
            $via[] = 'mail';
        }
        if (in_array('telegram', $this->channels, true) && $notifiable instanceof User && $notifiable->telegram_chat_id) {
            $via[] = TelegramChannel::class;
        }

        return $via;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $c = $this->content();
        $name = $notifiable instanceof User ? $notifiable->name : $this->order->ship_name;

        $mail = (new MailMessage)
            ->subject($c['title'])
            ->greeting('Hi ' . trim((string) $name) . ',');

        foreach ($c['lines'] as $line) {
            $mail->line($line);
        }
        if ($c['action']) {
            $mail->action($c['action'][0], $c['action'][1]);
        }

        // What was ordered
        $items = $this->order->items()->get();
        $mail->line('**Order ' . $this->order->number . '**');
        foreach ($items->take(10) as $item) {
            $mail->line("{$item->quantity} × {$item->variant_title} — " . $this->usd($item->line_total));
        }
        if ($items->count() > 10) {
            $mail->line('…and ' . ($items->count() - 10) . ' more');
        }
        if ((float) $this->order->discount > 0) {
            $mail->line('Discount' . ($this->order->coupon_code ? " ({$this->order->coupon_code})" : '') . ': −' . $this->usd($this->order->discount));
        }
        $mail->line('**Total: ' . $this->usd($this->order->total) . '**');

        return $mail->salutation('Thank you, ' . config('app.name'));
    }

    public function toArray(object $notifiable): array
    {
        $c = $this->content();

        return [
            'event'        => $this->event,
            'order_number' => $this->order->number,
            'title'        => $c['title'],
            'message'      => implode(' ', $c['lines']),
            'url'          => '/orders/' . $this->order->number, // page on the storefront
        ];
    }

    public function toTelegram(object $notifiable): array
    {
        $c = $this->content();
        $text = '<b>' . e($c['title']) . '</b>' . "\n\n" . e(implode("\n", $c['lines']))
            . "\n\n" . 'Total: <b>' . e($this->usd($this->order->total)) . '</b>';

        return [
            'text'   => $text,
            'button' => $c['action'] ? ['text' => $c['action'][0], 'url' => $c['action'][1]] : null,
        ];
    }

    /** ['title' => ..., 'lines' => [...], 'action' => [label, url] | null] */
    public function content(): array
    {
        $o = $this->order;
        $n = $o->number;
        $url = rtrim((string) config('app.frontend_url'), '/') . '/orders/' . $n;
        $view = ['View order', $url];
        $total = $this->usd($o->total);
        $isCod = $o->payment_method === 'cod';

        return match ($this->event) {
            self::PLACED => $isCod
                ? [
                    'title'  => "Order {$n} received",
                    'lines'  => [
                        "Thanks for your order! We'll call {$o->ship_phone} to confirm it before we ship.",
                        "Pay {$total} in cash to the courier when it arrives.",
                    ],
                    'action' => $view,
                ]
                : [
                    'title'  => "Order {$n}: please pay to confirm",
                    'lines'  => [
                        "Thanks for your order! Pay {$this->amountToPay()} by KHQR"
                            . ($o->payment_due_at ? ' before ' . $this->when($o->payment_due_at) : '') . ' to keep your items.',
                        'Open your order and scan the QR with ABA, ACLEDA, Wing or any Bakong app. It confirms by itself.',
                    ],
                    'action' => ['Pay now', $url],
                ],

            self::CONFIRMED => $isCod
                ? [
                    'title'  => "Order {$n} confirmed",
                    'lines'  => ["Thanks for confirming! We're getting your order ready. Pay {$total} to the courier when it arrives."],
                    'action' => $view,
                ]
                : [
                    'title'  => "Payment received: order {$n} confirmed",
                    'lines'  => ["We received your payment of {$this->amountPaid()}. We're getting your order ready and will tell you when it ships."],
                    'action' => $view,
                ],

            self::SHIPPED => [
                'title'  => "Order {$n} is on its way",
                'lines'  => array_values(array_filter([
                    'Your order has left our shop' . ($this->deliveryDays() ? " and should arrive in about {$this->deliveryDays()} business days." : '.'),
                    $o->tracking_number ? "Tracking number: {$o->tracking_number}" : null,
                    $isCod ? "Please have {$total} ready for the courier." : null,
                ])),
                'action' => $view,
            ],

            self::DELIVERED => [
                'title'  => "Order {$n} delivered",
                'lines'  => [
                    'Your order was delivered. Enjoy! If anything is wrong, reply to this email or contact us and we will help.',
                    'Happy with it? Open your order and tap "Write a review" to tell other customers.',
                ],
                'action' => ['Write a review', $url],
            ],

            self::CANCELLED => [
                'title'  => match ($o->cancelled_by) {
                    'system'   => "Order {$n} cancelled: not paid in time",
                    'customer' => "You cancelled order {$n}",
                    default    => "Order {$n} was cancelled",
                },
                'lines'  => array_values(array_filter([
                    match ($o->cancelled_by) {
                        'system'   => 'We did not receive the payment before the deadline, so the order was cancelled. Nothing was charged.',
                        'customer' => 'Your order was cancelled as you asked.',
                        default    => 'We are sorry: we had to cancel your order.',
                    },
                    $o->cancel_reason && $o->cancelled_by === 'staff' ? "Reason: {$o->cancel_reason}" : null,
                    (float) $o->amount_paid > 0 ? "You paid {$this->usd($o->amount_paid)}: we will refund it and contact you." : null,
                    'You are welcome to order again any time.',
                ])),
                'action' => $view,
            ],

            self::PAYMENT_REMINDER => [
                'title'  => "Reminder: pay for order {$n}",
                'lines'  => [
                    "Your order is waiting for its payment of {$this->amountToPay()}."
                        . ($o->payment_due_at ? ' If it is not paid by ' . $this->when($o->payment_due_at) . ', it will be cancelled.' : ''),
                    'Open your order and scan the QR to pay. Already paid? Open the order and tap "Paid, but this page didn\'t update?".',
                ],
                'action' => ['Pay now', $url],
            ],

            default => ['title' => "Order {$n} updated", 'lines' => [], 'action' => $view],
        };
    }

    private function amountToPay(): string
    {
        $o = $this->order;
        $due = $this->usd($o->balanceDue());
        if (ShopRules::bakongEnabled() && in_array('KHR', ShopRules::payCurrencies(), true)) {
            $riel = ShopRules::rielFor(ShopRules::cents($o->balanceDue()), ShopRules::khrPerUsd());

            return "{$due} (or " . number_format($riel) . ' ៛)';
        }

        return $o->payment_currency === 'KHR' && $o->payment_amount
            ? number_format((float) $o->payment_amount) . ' ៛'
            : $due;
    }

    private function amountPaid(): string
    {
        $o = $this->order;

        return $o->payment_currency === 'KHR' && $o->payment_amount
            ? number_format((float) $o->payment_amount) . ' ៛'
            : $this->usd($o->amount_paid > 0 ? $o->amount_paid : $o->total);
    }

    private function deliveryDays(): ?string
    {
        return ShopRules::hasProvince($this->order->ship_province)
            ? ShopRules::zone($this->order->ship_province)['delivery_days']
            : null;
    }

    private function when($time): string
    {
        return $time->copy()->timezone(config('shop.timezone', 'Asia/Phnom_Penh'))->format('j M, H:i');
    }

    private function usd($amount): string
    {
        return '$' . number_format((float) $amount, 2);
    }
}