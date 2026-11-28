<?php

namespace Tests\Feature;

use App\Models\ContactMessage;
use App\Models\Order;
use App\Models\User;
use App\Notifications\StaffAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\InteractsWithCatalog;
use Tests\Feature\Concerns\InteractsWithOrders;
use Tests\TestCase;

/** Admin > Messages, Users, Sales report; low-stock alerts; real best sellers. */
class AdminPeopleTest extends TestCase
{
    use RefreshDatabase, InteractsWithCatalog, InteractsWithOrders;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Notification::fake();

        config([
            'shop.free_shipping_over'        => 0,
            'shop.zones.capital'             => ['shipping_fee' => 2, 'cod_fee' => 0, 'delivery_days' => '1-3'],
            'shop.payment_methods'           => ['khqr', 'cod'],
            'shop.free_shipping_for_prepaid' => false,
            'shop.low_stock_at'              => 3,
            'telegram.bot_token'             => 'test-token',
            'telegram.bot_username'          => 'gammax_test_bot',
            'telegram.webhook_secret'        => null,
        ]);
    }

    private function order($product, int $qty = 1, string $status = Order::CONFIRMED): Order
    {
        $customer = $this->actingAsRole('customer');
        $this->postJson('/api/v1/orders', $this->checkout($this->makeAddress($customer)->id, [[$this->firstVariantId($product), $qty]]))->assertSuccessful();
        $order = Order::where('user_id', $customer->id)->latest('id')->firstOrFail();
        $order->update(['status' => $status]);

        return $order;
    }

    public function test_contact_messages_can_be_marked_done(): void
    {
        $m = ContactMessage::create(['name' => 'Dara', 'email' => 'dara@example.com', 'message' => 'Do you have RTX 5090?']);

        $this->actingAsRole('staff');
        $this->getJson('/api/v1/admin/contact-messages')->assertOk()->assertJsonPath('meta.new', 1)->assertJsonPath('data.0.email', 'dara@example.com');
        $this->patchJson("/api/v1/admin/contact-messages/{$m->id}", ['handled' => true])->assertOk();
        $this->getJson('/api/v1/admin/contact-messages')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/admin/contact-messages?status=handled')->assertJsonCount(1, 'data');
    }

    public function test_only_admins_block_users_or_change_roles_and_never_themselves(): void
    {
        $customer = User::factory()->create(['is_active' => true]);
        $customer->assignRole('customer');
        $customer->createToken('phone');

        $this->actingAsRole('staff');
        $this->getJson('/api/v1/admin/users?role=customer')->assertOk()->assertJsonPath('data.0.email', $customer->email);
        $this->patchJson("/api/v1/admin/users/{$customer->id}", ['is_active' => false])->assertForbidden();

        $admin = $this->actingAsRole('admin');
        $this->patchJson("/api/v1/admin/users/{$customer->id}", ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertSame(0, $customer->tokens()->count());

        $this->patchJson("/api/v1/admin/users/{$customer->id}", ['role' => 'staff'])->assertOk()->assertJsonPath('data.role', 'staff');
        $this->patchJson("/api/v1/admin/users/{$admin->id}", ['is_active' => false])->assertStatus(422);
    }

    public function test_the_sales_report_counts_confirmed_orders_only(): void
    {
        $product = $this->makeProduct([], [['price' => 100, 'stock_quantity' => 20]]);
        $this->order($product, 2);                       // 2 x 100 + 2 delivery = 202
        $this->order($product, 1, Order::DELIVERED);     // 100 + 2 = 102
        $this->order($product, 1, Order::CANCELLED);     // not a sale

        $this->actingAsRole('admin');
        $this->getJson('/api/v1/admin/reports/sales')
            ->assertOk()
            ->assertJsonPath('data.totals.orders', 2)
            ->assertJsonPath('data.totals.revenue', 304)
            ->assertJsonPath('data.totals.items', 3)
            ->assertJsonPath('data.totals.cancelled', 1)
            ->assertJsonPath('data.top_products.0.quantity', 3)
            ->assertJsonPath('data.previous.orders', 0); // nothing in the 30 days before

        $this->actingAsRole('staff');
        $this->getJson('/api/v1/admin/reports/sales')->assertForbidden(); // money totals: admins only
    }

    public function test_best_sellers_come_from_real_sales(): void
    {
        $quiet = $this->makeProduct(['name' => 'Quiet'], [['price' => 10, 'stock_quantity' => 20]]);
        $popular = $this->makeProduct(['name' => 'Popular'], [['price' => 10, 'stock_quantity' => 20]]);
        $this->order($popular, 3);

        $this->getJson('/api/v1/products?sort=best_selling')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Popular')
            ->assertJsonPath('data.0.sold_count', 3);
        $this->assertSame('Quiet', $this->getJson('/api/v1/products?sort=best_selling')->json('data.1.name'));
    }

    public function test_staff_hear_when_an_order_leaves_little_stock(): void
    {
        $staff = User::factory()->create(['telegram_chat_id' => '111']);
        $staff->assignRole('staff');

        $product = $this->makeProduct([], [['price' => 10, 'stock_quantity' => 4]]);
        $this->order($product, 2); // 2 left

        Notification::assertSentTo($staff, StaffAlert::class, fn ($n) => $n->event === StaffAlert::LOW_STOCK && str_contains($n->data['lines'], '2 left'));
    }
}
