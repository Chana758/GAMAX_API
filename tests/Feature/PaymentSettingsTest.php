<?php

namespace Tests\Feature;

use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\InteractsWithCatalog;
use Tests\Feature\Concerns\InteractsWithOrders;
use Tests\TestCase;

/** Admin → Settings → Payments: the riel rate and the currency a KHQR order asks first. */
class PaymentSettingsTest extends TestCase
{
    use RefreshDatabase, InteractsWithCatalog, InteractsWithOrders;

    private int $variantId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Http::preventStrayRequests();

        config([
            'shop.free_shipping_over'        => 0,
            'shop.zones.capital'             => ['shipping_fee' => 2, 'cod_fee' => 1, 'delivery_days' => '1-3'],
            'shop.payment_methods'           => ['khqr', 'cod'],
            'shop.free_shipping_for_prepaid' => false,
            'shop.khqr.currency'             => 'KHR',   // the printed QR (used only without Bakong)
            'shop.khqr.khr_per_usd'          => 4100,
            // Bakong on, the account takes both currencies
            'bakong.token'                   => 'test-token',
            'bakong.account_id'              => 'gammax@aclb',
            'bakong.currencies'              => ['KHR', 'USD'],
        ]);

        // $19.99 + $2 delivery = $21.99
        $this->variantId = $this->firstVariantId($this->makeProduct([], [['price' => 19.99, 'stock_quantity' => 10]]));
    }

    private function placeKhqr()
    {
        $user = $this->actingAsRole('customer');

        return $this->postJson('/api/v1/orders', $this->checkout($this->makeAddress($user)->id, [[$this->variantId, 1]], ['payment_method' => 'khqr']));
    }

    public function test_with_bakong_orders_ask_dollars_first_and_both_currencies_are_offered(): void
    {
        $this->getJson('/api/v1/settings')
            ->assertJsonPath('data.khqr.currency', 'USD')
            ->assertJsonPath('data.khqr.currencies', ['USD', 'KHR']) // dollars first
            ->assertJsonPath('data.khqr.khr_per_usd', 4100);

        $this->placeKhqr()
            ->assertCreated()
            ->assertJsonPath('data.payment_currency', 'USD')
            ->assertJsonPath('data.payment_amount', 21.99);
    }

    public function test_admin_changes_the_rate_and_the_currency_asked_first(): void
    {
        $admin = $this->actingAsRole('admin');

        $this->getJson('/api/v1/admin/settings/payments')
            ->assertOk()
            ->assertJsonPath('data.khr_per_usd', 4100)
            ->assertJsonPath('data.default_currency', 'USD')
            ->assertJsonPath('data.currencies', ['USD', 'KHR'])
            ->assertJsonPath('data.bakong', true);

        $this->putJson('/api/v1/admin/settings/payments', ['khr_per_usd' => 4050, 'default_currency' => 'khr'])
            ->assertOk()
            ->assertJsonPath('data.khr_per_usd', 4050)
            ->assertJsonPath('data.default_currency', 'KHR')
            ->assertJsonPath('data.updated_by', $admin->name);

        $this->getJson('/api/v1/settings')
            ->assertJsonPath('data.khqr.currency', 'KHR')
            ->assertJsonPath('data.khqr.khr_per_usd', 4050);

        // $21.99 x 4050 = 89,059.5 riel -> 89,100
        $number = $this->placeKhqr()
            ->assertCreated()
            ->assertJsonPath('data.payment_currency', 'KHR')
            ->assertJsonPath('data.payment_amount', 89100)
            ->assertJsonPath('data.payment_exchange_rate', 4050)
            ->json('data.number');

        // The QR in riel uses the new rate too
        $this->postJson("/api/v1/orders/{$number}/khqr", ['currency' => 'KHR'])
            ->assertOk()
            ->assertJsonPath('data.amount', 89100)
            ->assertJsonPath('data.exchange_rate', 4050);
        $this->assertSame(4050.0, (float) Order::sole()->payment_exchange_rate);
    }

    public function test_mistakes_are_refused(): void
    {
        $this->actingAsRole('admin');

        $this->putJson('/api/v1/admin/settings/payments', ['khr_per_usd' => 41])->assertJsonValidationErrors('khr_per_usd');
        $this->putJson('/api/v1/admin/settings/payments', ['default_currency' => 'EUR'])->assertJsonValidationErrors('default_currency');

        // The account takes dollars only: riel can't be asked first
        config(['bakong.currencies' => ['USD']]);
        $this->putJson('/api/v1/admin/settings/payments', ['default_currency' => 'KHR'])->assertJsonValidationErrors('default_currency');
    }

    public function test_staff_see_the_settings_but_only_admins_change_them(): void
    {
        $this->actingAsRole('staff');
        $this->getJson('/api/v1/admin/settings/payments')->assertOk();
        $this->putJson('/api/v1/admin/settings/payments', ['khr_per_usd' => 4000])->assertForbidden();

        $this->actingAsRole('customer');
        $this->getJson('/api/v1/admin/settings/payments')->assertForbidden();
    }

    public function test_without_bakong_the_printed_qr_currency_is_used(): void
    {
        config(['bakong.token' => null]);
        $this->actingAsRole('admin');
        $this->putJson('/api/v1/admin/settings/payments', ['khr_per_usd' => 4000])->assertOk();

        $this->getJson('/api/v1/settings')
            ->assertJsonPath('data.khqr.currency', 'KHR')
            ->assertJsonPath('data.khqr.currencies', ['KHR'])
            ->assertJsonPath('data.khqr.dynamic', false);

        // $21.99 x 4000 = 87,960 -> 88,000 riel
        $this->placeKhqr()->assertJsonPath('data.payment_currency', 'KHR')->assertJsonPath('data.payment_amount', 88000);
    }
}
