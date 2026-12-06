<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Concerns\InteractsWithCatalog;
use Tests\Feature\Concerns\InteractsWithOrders;
use Tests\TestCase;

/** Admin > Waiting list (back-in-stock requests) and Admin > Activity log. */
class AdminToolsTest extends TestCase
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
            'shop.low_stock_at'              => 0,
        ]);
    }

    public function test_waiting_list_groups_requests_by_option_and_only_admins_remove_them(): void
    {
        $product = $this->makeProduct(['name' => 'RTX 5090'], [['price' => 2000, 'stock_quantity' => 0]]);
        $variant = ProductVariant::where('product_id', $product->id)->firstOrFail();

        foreach (['a@example.com', 'b@example.com'] as $email) {
            $this->postJson("/api/v1/products/{$product->slug}/stock-alerts", ['email' => $email, 'variant_id' => $variant->id])->assertCreated();
        }

        $this->actingAsRole('customer');
        $this->getJson('/api/v1/admin/stock-alerts')->assertForbidden();

        $this->actingAsRole('staff');
        $this->getJson('/api/v1/admin/stock-alerts')
            ->assertOk()
            ->assertJsonPath('meta.people', 2)
            ->assertJsonPath('meta.options', 1)
            ->assertJsonPath('data.0.variant_id', $variant->id)
            ->assertJsonPath('data.0.waiting', 2)
            ->assertJsonPath('data.0.available', false)
            ->assertJsonPath('data.0.product.name', 'RTX 5090');

        $alerts = $this->getJson("/api/v1/admin/stock-alerts/variants/{$variant->id}")->assertOk()->assertJsonCount(2, 'data')->json('data');
        $this->deleteJson("/api/v1/admin/stock-alerts/{$alerts[0]['id']}")->assertForbidden();

        $this->actingAsRole('admin');
        $this->deleteJson("/api/v1/admin/stock-alerts/{$alerts[0]['id']}")->assertOk();
        $this->getJson('/api/v1/admin/stock-alerts')->assertJsonPath('data.0.waiting', 1);
        $this->assertDatabaseHas('activity_logs', ['action' => 'stock_alert.deleted', 'subject_id' => $variant->id]);

        // Searching for another product shows nothing
        $this->getJson('/api/v1/admin/stock-alerts?search=keyboard')->assertJsonCount(0, 'data');
    }

    public function test_admin_changes_are_logged_with_old_and_new_values_but_customer_orders_are_not(): void
    {
        $product = $this->makeProduct(['name' => 'Ryzen 7'], [['price' => 300]]);
        $variant = ProductVariant::where('product_id', $product->id)->firstOrFail();

        $staff = $this->actingAsRole('staff');
        $this->putJson("/api/v1/admin/variants/{$variant->id}", ['price' => 280])->assertOk();
        // Saving again without a real change writes nothing
        $this->putJson("/api/v1/admin/variants/{$variant->id}", ['price' => 280])->assertOk();

        $this->assertSame(1, Activity::count());
        $row = Activity::firstOrFail();
        $this->assertSame('variant.updated', $row->action);
        $this->assertSame($staff->id, $row->user_id);
        $this->assertEqualsWithDelta(300, (float) $row->changes['price'][0], 0.001);
        $this->assertEqualsWithDelta(280, (float) $row->changes['price'][1], 0.001);
        $this->assertStringContainsString('price', $row->description);

        // A customer's order takes stock too, but it is not an admin change
        $customer = $this->actingAsRole('customer');
        $this->postJson('/api/v1/orders', $this->checkout($this->makeAddress($customer)->id, [[$variant->id, 1]]))->assertSuccessful();
        $this->assertSame(1, Activity::count());

        // Staff can't read the log; admins can, with filters
        $this->actingAsRole('staff');
        $this->getJson('/api/v1/admin/activity')->assertForbidden();

        $this->actingAsRole('admin');
        $this->getJson('/api/v1/admin/activity?group=products')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.user.id', $staff->id)
            ->assertJsonPath('data.0.type', 'variant')
            ->assertJsonPath('meta.people.0.id', $staff->id);
        $this->getJson('/api/v1/admin/activity?group=orders')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/admin/activity?search=ryzen')->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/admin/activity?user_id={$customer->id}")->assertJsonCount(0, 'data');
    }

    public function test_staff_get_their_permissions_for_the_admin_menu(): void
    {
        $this->actingAsRole('staff');
        $perms = $this->getJson('/api/v1/auth/me')->assertOk()->json('data.permissions');
        $this->assertContains('brand.view', $perms);
        $this->assertContains('stock_alert.view', $perms);
        $this->assertNotContains('activity.view', $perms);
        $this->assertNotContains('stock_alert.delete', $perms);

        $this->actingAsRole('customer');
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.permissions', []);
    }

    public function test_settings_and_account_changes_are_logged(): void
    {
        $this->actingAsRole('admin');

        $this->putJson('/api/v1/admin/settings/payments', ['khr_per_usd' => 4321])->assertOk();
        $row = Activity::where('action', 'settings.updated')->latest('id')->firstOrFail();
        $this->assertEqualsWithDelta(4100, (float) $row->changes['khr_per_usd'][0], 0.01);
        $this->assertEqualsWithDelta(4321, (float) $row->changes['khr_per_usd'][1], 0.01);

        $customer = User::factory()->create(['is_active' => true]);
        $customer->assignRole('customer');
        $this->patchJson("/api/v1/admin/users/{$customer->id}", ['is_active' => false])->assertOk();
        $this->patchJson("/api/v1/admin/users/{$customer->id}", ['role' => 'staff'])->assertOk();

        $this->assertDatabaseHas('activity_logs', ['action' => 'user.blocked', 'subject_type' => 'user', 'subject_id' => $customer->id]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'user.role_changed', 'subject_id' => $customer->id]);
    }
}
