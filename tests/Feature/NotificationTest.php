<?php

namespace Tests\Feature;

use App\Models\ContactMessage;
use App\Models\Order;
use App\Models\User;
use App\Notifications\ContactReceived;
use App\Notifications\OrderUpdate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\InteractsWithCatalog;
use Tests\Feature\Concerns\InteractsWithOrders;
use Tests\TestCase;

/** Customers hear about their orders (email, bell, Telegram); staff get Telegram alerts; the Contact page works. */
class NotificationTest extends TestCase
{
    use RefreshDatabase, InteractsWithCatalog, InteractsWithOrders;

    private int $variantId;

    /** What the fake Telegram returns to getUpdates */
    private array $updates = [];

    private ?int $telegramStatus = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();

        config([
            'shop.free_shipping_over'        => 0,
            'shop.zones.capital'             => ['shipping_fee' => 2, 'cod_fee' => 0, 'delivery_days' => '1-3'],
            'shop.payment_methods'           => ['khqr', 'cod'],
            'shop.free_shipping_for_prepaid' => false,
            'shop.khqr.currency'             => 'USD',
            'shop.khqr.pay_within_hours'     => 24,
            'shop.contact.email'             => 'shop@example.com',
            'app.frontend_url'               => 'https://gammax.example',
            'telegram.bot_token'             => null,
            'telegram.bot_username'          => null,
            'telegram.webhook_secret'        => null,
        ]);

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if ($this->telegramStatus) {
                return Http::response(['ok' => false, 'description' => 'Forbidden: bot was blocked by the user'], $this->telegramStatus);
            }
            $result = str_ends_with($request->url(), '/getUpdates') ? $this->updates : true;

            return Http::response(['ok' => true, 'result' => $result]);
        });

        $this->variantId = $this->firstVariantId($this->makeProduct([], [['price' => 19.99, 'stock_quantity' => 10]]));
    }

    private function enableTelegram(): void
    {
        config(['telegram.bot_token' => '123:test', 'telegram.bot_username' => 'gammax_test_bot']);
    }

    private function place(User $user, string $method = 'khqr'): string
    {
        Sanctum::actingAs($user);
        $address = $user->addresses()->first() ?? $this->makeAddress($user);

        return $this->postJson('/api/v1/orders', $this->checkout($address->id, [[$this->variantId, 1]], ['payment_method' => $method]))
            ->assertCreated()
            ->json('data.number');
    }

    private function staffUpdate(string $number, array $data): void
    {
        $this->actingAsRole('staff');
        $this->patchJson("/api/v1/admin/orders/{$number}", $data)->assertOk();
    }

    private function sentEvents(User $user): array
    {
        return Notification::sent($user, OrderUpdate::class)->map(fn (OrderUpdate $n) => $n->event)->unique()->values()->all();
    }

    public function test_the_customer_hears_about_every_step_of_a_khqr_order(): void
    {
        Notification::fake();
        $customer = $this->actingAsRole('customer');
        $number = $this->place($customer);

        $this->staffUpdate($number, ['status' => 'confirmed']);   // money seen in the bank app
        $this->staffUpdate($number, ['status' => 'processing']);  // nothing new for the customer
        $this->staffUpdate($number, ['status' => 'shipped', 'tracking_number' => 'VET-123456']);
        $this->staffUpdate($number, ['status' => 'delivered']);

        $this->assertSame(['placed', 'confirmed', 'shipped', 'delivered'], $this->sentEvents($customer));

        // The bell right away, email and Telegram through the queue
        Notification::assertSentTo($customer, OrderUpdate::class, fn (OrderUpdate $n, array $channels) => $n->event === 'shipped' && $channels === ['database']);
        Notification::assertSentTo($customer, OrderUpdate::class, fn (OrderUpdate $n, array $channels) => $n->event === 'shipped' && $channels === ['mail']);
    }

    public function test_what_the_messages_say(): void
    {
        $customer = $this->actingAsRole('customer');
        $order = Order::where('number', $this->place($customer))->first();

        $placed = (new OrderUpdate($order, OrderUpdate::PLACED))->content();
        $this->assertStringContainsString('please pay to confirm', $placed['title']);
        $this->assertStringContainsString('Pay $21.99 by KHQR before', $placed['lines'][0]);
        $this->assertSame(['Pay now', "https://gammax.example/orders/{$order->number}"], $placed['action']);

        $order->update(['tracking_number' => 'VET-1', 'status' => Order::CANCELLED, 'cancelled_by' => 'staff', 'cancel_reason' => 'Out of stock']);
        $cancelled = (new OrderUpdate($order->fresh(), OrderUpdate::CANCELLED))->content();
        $this->assertSame("Order {$order->number} was cancelled", $cancelled['title']);
        $this->assertContains('Reason: Out of stock', $cancelled['lines']);

        $mail = (new OrderUpdate($order->fresh(), OrderUpdate::CANCELLED))->toMail($customer);
        $this->assertSame("Order {$order->number} was cancelled", $mail->subject);
        $this->assertStringContainsString('Total: $21.99', implode(' ', array_merge($mail->introLines, $mail->outroLines)));
    }

    public function test_cancellations_say_who_cancelled_and_why(): void
    {
        Notification::fake();
        $dara = $this->actingAsRole('customer');
        $mine = $this->place($dara);
        Sanctum::actingAs($dara);
        $this->postJson("/api/v1/orders/{$mine}/cancel")->assertOk();

        $sok = $this->actingAsRole('customer');
        $this->place($sok);
        $this->travel(25)->hours();
        $this->artisan('orders:cancel-unpaid')->assertSuccessful();

        Notification::assertSentTo($dara, OrderUpdate::class, fn (OrderUpdate $n) => $n->event === 'cancelled'
            && $n->order->cancelled_by === 'customer');
        Notification::assertSentTo($sok, OrderUpdate::class, fn (OrderUpdate $n) => $n->event === 'cancelled'
            && str_contains($n->content()['title'], 'not paid in time'));
    }

    public function test_one_payment_reminder_3_hours_before_the_deadline(): void
    {
        Notification::fake();
        $customer = $this->actingAsRole('customer');
        $this->place($customer);
        $cod = $this->place($customer, 'cod'); // COD: never reminded

        $this->artisan('orders:remind-unpaid')->expectsOutput('Sent 0 payment reminder(s).');

        $this->travel(21)->hours();
        $this->travel(30)->minutes();
        $this->artisan('orders:remind-unpaid')->expectsOutput('Sent 1 payment reminder(s).');
        $this->artisan('orders:remind-unpaid')->expectsOutput('Sent 0 payment reminder(s).');

        Notification::assertSentTo($customer, OrderUpdate::class, fn (OrderUpdate $n) => $n->event === 'payment_reminder' && $n->order->number !== $cod);
    }

    public function test_the_bell_lists_notifications_and_marks_them_read(): void
    {
        $customer = $this->actingAsRole('customer');
        $number = $this->place($customer);
        $this->travel(1)->minutes();
        $this->staffUpdate($number, ['status' => 'confirmed']);

        Sanctum::actingAs($customer);
        $this->getJson('/api/v1/notifications/unread-count')->assertJsonPath('data.unread', 2);

        $list = $this->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.event', 'confirmed')
            ->assertJsonPath('data.0.order_number', $number)
            ->assertJsonPath('data.0.url', "/orders/{$number}")
            ->assertJsonPath('data.0.read_at', null)
            ->assertJsonPath('meta.unread', 2)
            ->json('data');

        $this->postJson("/api/v1/notifications/{$list[0]['id']}/read")->assertOk();
        $this->getJson('/api/v1/notifications/unread-count')->assertJsonPath('data.unread', 1);
        $this->postJson('/api/v1/notifications/read-all')->assertOk();
        $this->getJson('/api/v1/notifications/unread-count')->assertJsonPath('data.unread', 0);

        // Someone else's notification can't be touched
        $this->actingAsRole('customer');
        $this->postJson("/api/v1/notifications/{$list[0]['id']}/read")->assertNotFound();
        $this->getJson('/api/v1/notifications')->assertJsonCount(0, 'data');
    }

    public function test_connecting_telegram_and_getting_order_messages_there(): void
    {
        $this->enableTelegram();
        $customer = $this->actingAsRole('customer');

        $this->getJson('/api/v1/telegram')->assertJsonPath('data.enabled', true)->assertJsonPath('data.connected', false);

        $url = $this->postJson('/api/v1/telegram/link')->assertOk()->json('data.url');
        $this->assertStringStartsWith('https://t.me/gammax_test_bot?start=', $url);
        $code = substr($url, strpos($url, '=') + 1);

        // The customer presses Start in Telegram; the website asks while it waits
        $this->updates = [[
            'update_id' => 7,
            'message'   => ['chat' => ['id' => 5551234, 'type' => 'private'], 'from' => ['username' => 'dara_kh'], 'text' => "/start {$code}"],
        ]];
        $this->getJson('/api/v1/telegram')
            ->assertJsonPath('data.connected', true)
            ->assertJsonPath('data.username', 'dara_kh');
        $this->assertSame('5551234', $customer->fresh()->telegram_chat_id);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/sendMessage') && $r['chat_id'] === 5551234
            && str_contains($r['text'], 'Connected'));

        // Order updates now also go to Telegram
        $this->updates = [];
        $number = $this->place($customer);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/sendMessage') && $r['chat_id'] === '5551234'
            && str_contains($r['text'], $number) && ($r['reply_markup']['inline_keyboard'][0][0]['text'] ?? null) === 'Pay now');

        // The code works once
        Sanctum::actingAs($customer);
        $this->deleteJson('/api/v1/telegram/link')->assertJsonPath('data.connected', false);
        $this->assertNull($customer->fresh()->telegram_chat_id);
    }

    public function test_a_customer_who_blocked_the_bot_is_unlinked(): void
    {
        $this->enableTelegram();
        $customer = $this->actingAsRole('customer');
        $customer->forceFill(['telegram_chat_id' => '999'])->save();

        $this->telegramStatus = 403;
        $this->place($customer);

        $this->assertNull($customer->fresh()->telegram_chat_id);
    }

    public function test_webhook_mode(): void
    {
        $this->enableTelegram();
        config(['telegram.webhook_secret' => 'hook-secret-123']);
        $customer = $this->actingAsRole('customer');
        $code = substr($this->postJson('/api/v1/telegram/link')->json('data.url'), -32);

        $update = ['update_id' => 1, 'message' => ['chat' => ['id' => 42, 'type' => 'private'], 'from' => [], 'text' => "/start {$code}"]];

        $this->postJson('/api/v1/telegram/webhook/wrong', $update, ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret-123'])->assertNotFound();
        $this->postJson('/api/v1/telegram/webhook/hook-secret-123', $update)->assertNotFound(); // header missing
        $this->postJson('/api/v1/telegram/webhook/hook-secret-123', $update, ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret-123'])->assertOk();

        $this->assertSame('42', $customer->fresh()->telegram_chat_id);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/getUpdates'));
    }

    public function test_staff_with_telegram_get_alerts(): void
    {
        $this->enableTelegram();
        $staff = $this->actingAsRole('staff');
        $staff->forceFill(['telegram_chat_id' => '777'])->save();

        $customer = $this->actingAsRole('customer');
        $cod = $this->place($customer, 'cod');
        $order = Order::where('number', $cod)->firstOrFail();
        // Who ordered, where it goes, what is in it
        Http::assertSent(fn (Request $r) => $r['chat_id'] === '777' && str_contains($r['text'], "New order {$cod}") && str_contains($r['text'], 'Call')
            && str_contains($r['text'], $order->ship_phone) && str_contains($r['text'], $order->ship_province)
            && str_contains($r['text'], $order->items()->first()->product_name) && str_contains($r['text'], 'Total $'));

        $khqr = $this->place($customer);
        Sanctum::actingAs($customer);
        $this->postJson("/api/v1/orders/{$khqr}/payment")->assertOk(); // "I've paid"
        Http::assertSent(fn (Request $r) => $r['chat_id'] === '777' && str_contains($r['text'], "Payment to check: {$khqr}"));

        // Staff record the money: the alert says who paid, how much and the reference
        Sanctum::actingAs($staff);
        $total = (float) Order::where('number', $khqr)->value('total');
        $this->postJson("/api/v1/admin/orders/{$khqr}/payments", [
            'method' => 'khqr', 'currency' => 'USD', 'amount' => $total, 'reference' => 'ACL-778899', 'payer_name' => 'Sok Dara',
        ])->assertCreated();
        Http::assertSent(fn (Request $r) => $r['chat_id'] === '777' && str_contains($r['text'], "Paid: {$khqr}")
            && str_contains($r['text'], 'Sok Dara') && str_contains($r['text'], 'ACL-778899') && str_contains($r['text'], 'Recorded by'));
    }

    public function test_the_contact_page_emails_the_shop(): void
    {
        Notification::fake();

        $this->postJson('/api/v1/contact', ['name' => 'Dara', 'email' => 'dara@example.com', 'message' => 'Do you have the RTX 5090 in stock?'])
            ->assertCreated();

        $message = ContactMessage::sole();
        $this->assertSame('Dara', $message->name);
        Notification::assertSentOnDemand(ContactReceived::class, function (ContactReceived $n, array $channels, AnonymousNotifiable $to) {
            $mail = $n->toMail($to);

            return $to->routes['mail'] === 'shop@example.com' && $mail->replyTo[0][0] === 'dara@example.com';
        });

        // Robots (hidden field filled): accepted, nothing saved or sent
        $this->postJson('/api/v1/contact', ['name' => 'Bot', 'email' => 'bot@example.com', 'message' => 'Buy cheap followers now!!!', 'website' => 'http://spam'])
            ->assertCreated();
        $this->assertSame(1, ContactMessage::count());

        $this->postJson('/api/v1/contact', ['name' => '', 'email' => 'nope', 'message' => 'hi'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'email', 'message']);
    }

    public function test_the_storefront_gets_the_shop_contact_details(): void
    {
        config(['shop.contact.phone' => null]);

        $this->getJson('/api/v1/settings')
            ->assertJsonPath('data.contact.email', 'shop@example.com')
            ->assertJsonPath('data.contact.phone', null);
    }
}
