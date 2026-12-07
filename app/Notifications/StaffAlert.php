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

        $text = '🛒 <b>New order ' . $this->esc($order->number) . '</b> '
            . ($isCod ? '(COD)' : '(KHQR)') . "\n\n";

        // Who ordered, where it goes, what is in it
        $text .= 'Customer: ' . $this->esc((string) $order->ship_name) . "\n";
        $text .= 'Phone: ' . $this->esc((string) $order->ship_phone) . "\n";
        $text .= 'Province: ' . $this->esc((string) $order->ship_province) . "\n";

        // Optional map pin chosen by the customer at checkout.
        // Order::mapsLink() is the same helper the API uses for `map_url`.
        $mapUrl = Order::mapsLink($order->ship_latitude, $order->ship_longitude);

        if ($mapUrl) {
            $text .= '📍 <a href="' . htmlspecialchars($mapUrl, ENT_COMPAT, 'UTF-8') . '">Open map pin</a>' . "\n";
        }

        $text .= "\n";

        $text .= "Items:\n" . $this->itemLines($order) . "\n\n";

        $text .= '<b>Total ' . $money . "</b>\n";
        $text .= 'Payment: ' . $this->esc(strtoupper((string) $order->payment_method)) . "\n";
        $text .= 'Status: ' . $this->esc(strtoupper((string) $order->status)) . "\n\n";

        $text .= $isCod
            ? '☎️ Call the customer to confirm this COD order.'
            : '💳 Waiting for the customer to complete KHQR payment.';

        return $text;
    }

    private function paidText(Order $order, string $money): string
    {
        $order->load('payments.recorder:id,name');

        $payment = $order->payments->sortByDesc('id')->first();

        $text = '💰 <b>Paid: ' . $this->esc($order->number) . "</b>\n\n";
        $text .= 'Order total: <b>' . $money . "</b>\n";

        if ($payment) {
            $amount = (float) ($payment->amount_received ?? $payment->amount ?? 0);
            $currency = $payment->currency ?? 'USD';

            $text .= 'Received: <b>'
                . number_format($amount, 2)
                . ' '
                . $this->esc((string) $currency)
                . "</b>\n";

            $text .= 'Method: <b>'
                . $this->esc(strtoupper((string) $payment->method))
                . "</b>\n";

            if ($payment->payer_name ?? null) {
                $text .= 'Payer: ' . $this->esc((string) $payment->payer_name) . "\n";
            }

            if ($payment->reference) {
                $text .= 'Reference: <code>'
                    . $this->esc((string) $payment->reference)
                    . "</code>\n";
            }

            if ($payment->recorder) {
                $text .= 'Recorded by: '
                    . $this->esc((string) $payment->recorder->name)
                    . "\n";
            }
        }

        $text .= 'Payment status: <b>'
            . $this->esc(strtoupper((string) $order->payment_status))
            . "</b>\n\n";

        $text .= $order->payment_method === 'cod'
            ? '📦 COD payment has been recorded. Continue the delivery workflow.'
            : '✅ Payment confirmed. Continue preparing the order.';

        return $text;
    }

    private function paymentCheckText(Order $order, string $money): string
    {
        $text = '🔎 <b>Payment to check: ' . $this->esc($order->number) . "</b>\n\n";
        $text .= 'Total: <b>' . $money . "</b>\n";
        $text .= 'Payment status: <b>'
            . $this->esc(strtoupper((string) $order->payment_status))
            . "</b>\n";

        if ($order->payment_reference) {
            $text .= 'Reference: <code>'
                . $this->esc((string) $order->payment_reference)
                . "</code>\n";
        }

        $text .= "\nPlease verify the payment in the bank app.";

        return $text;
    }

    /** One "• Product × qty" line per item (first 10). */
    private function itemLines(Order $order): string
    {
        $order->loadMissing('items');

        $lines = $order->items->take(10)->map(function ($item) {
            $qty = (int) ($item->quantity ?? $item->qty ?? 1);

            return '• ' . $this->esc((string) $item->product_name) . ' × ' . max(1, $qty);
        });

        $extra = $order->items->count() - 10;

        if ($extra > 0) {
            $lines->push("… and {$extra} more");
        }

        return $lines->implode("\n");
    }

    /** Escape for Telegram HTML (only & < > matter). */
    private function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_NOQUOTES, 'UTF-8');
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