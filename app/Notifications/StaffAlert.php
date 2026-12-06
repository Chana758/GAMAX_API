<?php

namespace App\Notifications;

use App\Models\ContactMessage;
use App\Models\Order;
use App\Notifications\Channels\TelegramChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class StaffAlert extends Notification implements ShouldQueue
{
    use Queueable;

    public const NEW_ORDER = 'new_order';
    public const PAID = 'paid';
    public const PAYMENT_CHECK = 'payment_check';
    public const CONTACT = 'contact';
    public const QUESTION = 'question';
    public const LOW_STOCK = 'low_stock';

    public int $tries = 3;

    public function backoff(): array
    {
        return [60, 300];
    }

    public function __construct(
        public string $event,
        public ?Order $order = null,
        public ?ContactMessage $contact = null,
        public array $data = [],
    ) {
    }

    public function via(object $notifiable): array
    {
        return [TelegramChannel::class];
    }

    /**
     * Stored in the `notifications` table and read by the React admin bell.
     * `url` is a RELATIVE path (e.g. /admin/orders/GMX-261206-MELZ) so that
     * React Router can navigate to it directly.
     */
    public function toArray(object $notifiable): array
    {
        $order = $this->order;

        [$title, $message] = match ($this->event) {
            self::NEW_ORDER => [
                'New order received',
                $order
                    ? "Order {$order->number} has been placed."
                    : 'A new order has been placed.',
            ],

            self::PAID => [
                'Payment received',
                $order
                    ? "Payment for order {$order->number} has been confirmed."
                    : 'A payment has been confirmed.',
            ],

            self::PAYMENT_CHECK => [
                'Payment needs checking',
                $order
                    ? "Payment for order {$order->number} needs staff verification."
                    : 'A payment needs staff verification.',
            ],

            self::CONTACT => [
                'New contact message',
                'A customer has sent a contact message.',
            ],

            self::QUESTION => [
                'New product question',
                'A customer has submitted a product question.',
            ],

            self::LOW_STOCK => [
                'Low stock alert',
                Str::limit(strip_tags((string) ($this->data['lines'] ?? 'Stock is running low.')), 250),
            ],

            default => [
                'Shop notification',
                'There is a new shop notification.',
            ],
        };

        return [
            'event' => $this->event,
            'title' => $title,
            'message' => $message,
            'order_id' => $order?->id,
            'order_number' => $order?->number,
            'url' => $this->adminPath(),
            'data' => $this->data,
            'created_at' => now()->toISOString(),
        ];
    }

    public function toDatabase(object $notifiable): array
    {
        return $this->toArray($notifiable);
    }

    public function toTelegram(object $notifiable): array
    {
        $order = $this->order;

        $money = $order
            ? '$' . number_format((float) $order->total, 2)
            : '';

        $text = match ($this->event) {
            self::NEW_ORDER => $order
                ? $this->newOrderText($order, $money)
                : '🛒 <b>NEW ORDER</b>',

            self::PAID => $order
                ? $this->paidText($order, $money)
                : '💰 <b>PAYMENT RECEIVED</b>',

            self::PAYMENT_CHECK => $order
                ? $this->paymentCheckText($order, $money)
                : '🔎 <b>PAYMENT NEEDS CHECKING</b>',

            self::CONTACT => $this->contactText(),

            self::QUESTION => $this->questionText(),

            self::LOW_STOCK => $this->lowStockText(),

            default => '🔔 <b>SHOP NOTIFICATION</b>',
        };

        return [
            'text' => $text,
            'button' => [
                'text' => $this->buttonLabel(),
                // Telegram needs a full URL, so point it at the React app.
                'url' => $this->frontendUrl($this->adminPath()),
            ],
        ];
    }

    private function newOrderText(Order $order, string $money): string
    {
        $isCod = $order->payment_method === 'cod';

        $text = $isCod
            ? '🛒 <b>NEW COD ORDER</b>'
            : '🛒 <b>NEW KHQR ORDER</b>';

        $text .= "\n\n";
        $text .= "Order: <b>" . e($order->number) . "</b>\n";
        $text .= "Total: <b>{$money}</b>\n";
        $text .= "Payment: <b>" . e(strtoupper((string) $order->payment_method)) . "</b>\n";
        $text .= "Status: <b>" . e(strtoupper((string) $order->status)) . "</b>\n";
        $text .= "Customer: " . e((string) $order->ship_name) . "\n";
        $text .= "Phone: " . e((string) $order->ship_phone) . "\n";

        $text .= "\n";

        $text .= $isCod
            ? '☎️ Please contact the customer to confirm this COD order.'
            : '💳 Waiting for the customer to complete KHQR payment.';

        return $text;
    }

    private function paidText(Order $order, string $money): string
    {
        $order->loadMissing('payments.recorder:id,name');

        $payment = $order->payments->sortByDesc('id')->first();

        $text = "💰 <b>PAYMENT RECEIVED</b>\n\n";
        $text .= "Order: <b>" . e($order->number) . "</b>\n";
        $text .= "Order total: <b>{$money}</b>\n";

        if ($payment) {
            $amount = (float) ($payment->amount_received ?? $payment->amount ?? 0);
            $currency = $payment->currency ?? 'USD';

            $text .= "Received: <b>"
                . number_format($amount, 2)
                . ' '
                . e($currency)
                . "</b>\n";

            $text .= "Method: <b>"
                . e(strtoupper((string) $payment->method))
                . "</b>\n";

            if ($payment->reference) {
                $text .= "Reference: <code>"
                    . e((string) $payment->reference)
                    . "</code>\n";
            }

            if ($payment->recorder) {
                $text .= "Recorded by: "
                    . e((string) $payment->recorder->name)
                    . "\n";
            }
        }

        $text .= "Payment status: <b>"
            . e(strtoupper((string) $order->payment_status))
            . "</b>\n";

        $text .= "\n";

        if ($order->payment_method === 'cod') {
            $text .= '📦 COD payment has been recorded. Continue the delivery workflow.';
        } else {
            $text .= '✅ Payment confirmed. Continue preparing the order.';
        }

        return $text;
    }

    private function paymentCheckText(Order $order, string $money): string
    {
        $text = "🔎 <b>PAYMENT NEEDS CHECKING</b>\n\n";
        $text .= "Order: <b>" . e($order->number) . "</b>\n";
        $text .= "Total: <b>{$money}</b>\n";
        $text .= "Payment status: <b>"
            . e(strtoupper((string) $order->payment_status))
            . "</b>\n";

        if ($order->payment_reference) {
            $text .= "Reference: <code>"
                . e((string) $order->payment_reference)
                . "</code>\n";
        }

        $text .= "\nPlease verify the payment in the bank app.";

        return $text;
    }

    private function contactText(): string
    {
        $contact = $this->contact;

        if (! $contact) {
            return '📩 <b>NEW CONTACT MESSAGE</b>';
        }

        return "📩 <b>NEW CONTACT MESSAGE</b>\n\n"
            . "Name: " . e((string) $contact->name) . "\n"
            . "Email: " . e((string) $contact->email) . "\n\n"
            . e((string) $contact->message);
    }

    private function questionText(): string
    {
        $product = $this->data['product'] ?? 'Product';
        $question = $this->data['question'] ?? '';

        return "❓ <b>NEW PRODUCT QUESTION</b>\n\n"
            . "Product: " . e((string) $product) . "\n"
            . "Question: " . e((string) $question);
    }

    private function lowStockText(): string
    {
        return "⚠️ <b>LOW STOCK ALERT</b>\n\n"
            . (string) ($this->data['lines'] ?? 'Stock is running low.');
    }

    private function buttonLabel(): string
    {
        return match ($this->event) {
            self::NEW_ORDER => 'View New Order',
            self::PAID => 'View Paid Order',
            self::PAYMENT_CHECK => 'Check Payment',
            self::CONTACT => 'View Message',
            self::QUESTION => 'View Question',
            self::LOW_STOCK => 'View Products',
            default => 'Open Admin',
        };
    }

    /**
     * In-app path for the React admin (relative, no host).
     * Must match the routes in AppRoutes.jsx (orders/:number, messages, ...).
     */
    private function adminPath(): string
    {
        return match ($this->event) {
            self::NEW_ORDER, self::PAID, self::PAYMENT_CHECK => $this->order
                ? '/admin/orders/' . rawurlencode((string) $this->order->number)
                : '/admin/orders',

            self::CONTACT => '/admin/messages',
            self::QUESTION => '/admin/questions',
            self::LOW_STOCK => '/admin/products',

            default => '/admin',
        };
    }

    /**
     * Full URL of the React app (used by Telegram buttons).
     */
    private function frontendUrl(string $path): string
    {
        return rtrim((string) config('app.frontend_url'), '/') . $path;
    }
}