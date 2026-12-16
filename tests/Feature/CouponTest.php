<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\InteractsWithCatalog;
use Tests\Feature\Concerns\InteractsWithOrders;
use Tests\TestCase;

/** Promo codes: admins make them, customers type them at checkout, the server works out the money. */
class CouponTest extends TestCase
{
    use RefreshDatabase, InteractsWithCatalog, InteractsWithOrders;

    private int $variantId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();

        config([
            'shop.free_shipping_over'        => 0,
            'shop.zones.capital'             => ['shipping_fee' => 2, 'cod_fee' => 1, 'delivery_days' => '1-3'],
            'shop.payment_methods'           => ['khqr', 'cod'],
            'shop.free_shipping_for_prepaid' => false,
            'shop.khqr.currency'             => 'USD',
            'shop.cod_max_total'             => null,
        ]);

        // $100 an item, $2 delivery to Phnom Penh
        $this->variantId = $this->firstVariantId($this->makeProduct([], [['price' => 100, 'stock_quantity' => 20]]));
    }

    private function coupon(array $attributes = []): Coupon
    {
        return Coupon::create($attributes + ['code' => 'SAVE10', 'type' => Coupon::PERCENT, 'value' => 10]);
    }

    /** Quote for $quantity items with this code, as the current customer. */
    private function quote(?string $code, int $quantity = 1, ?User $user = null)
    {
        $user ??= $this->actingAsRole('customer');
        $address = $this->makeAddress($user);

        return $this->postJson('/api/v1/orders/quote', $this->checkout($address->id, [[$this->variantId, $quantity]], [
            'payment_method' => 'khqr',
            'coupon_code'    => $code,
        ]));
    }

    private function place(User $user, ?string $code, int $quantity = 1)
    {
        $address = $user->addresses()->first() ?? $this->makeAddress($user);

        return $this->postJson('/api/v1/orders', $this->checkout($address->id, [[$this->variantId, $quantity]], [
            'payment_method' => 'khqr',
            'coupon_code'    => $code,
        ]));
    }

    public function test_admin_manages_coupons(): void
    {
        $this->actingAsRole('admin');

        $id = $this->postJson('/api/v1/admin/coupons', [
            'code'          => ' new year26 ', // spaces removed, capitals
            'type'          => 'percent',
            'value'         => 15,
            'max_discount'  => 50,
            'free_shipping' => true,
            'usage_limit'   => 100,
            'ends_at'       => '2027-01-31T23:59:00+07:00',
        ])
            ->assertCreated()
            ->assertJsonPath('data.code', 'NEWYEAR26')
            ->assertJsonPath('data.label', '15% off (up to $50.00) + free delivery')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.uses', 0)
            ->assertJsonPath('data.ends_at', '2027-01-31T16:59:00+00:00')
            ->json('data.id');

        $this->putJson("/api/v1/admin/coupons/{$id}", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.status', 'off')
            ->assertJsonPath('data.value', 15);

        $this->getJson('/api/v1/admin/coupons')->assertOk()->assertJsonCount(1, 'data');

        // Same code twice, percent over 100, nothing given, end before start
        $this->postJson('/api/v1/admin/coupons', ['code' => 'NEWYEAR26', 'type' => 'fixed', 'value' => 5])->assertJsonValidationErrors('code');
        $this->postJson('/api/v1/admin/coupons', ['code' => 'BIG', 'type' => 'percent', 'value' => 120])->assertJsonValidationErrors('value');
        $this->postJson('/api/v1/admin/coupons', ['code' => 'NOTHING', 'type' => 'fixed', 'value' => 0])->assertJsonValidationErrors('value');
        $this->postJson('/api/v1/admin/coupons', [
            'code' => 'DATES', 'type' => 'fixed', 'value' => 5,
            'starts_at' => '2027-02-01T00:00:00+07:00', 'ends_at' => '2027-01-01T00:00:00+07:00',
        ])->assertJsonValidationErrors('ends_at');

        $this->deleteJson("/api/v1/admin/coupons/{$id}")->assertOk();
        $this->assertSame(0, Coupon::count());
    }

    public function test_staff_cannot_see_or_change_coupons(): void
    {
        $coupon = $this->coupon();

        $this->actingAsRole('staff');
        $this->getJson('/api/v1/admin/coupons')->assertForbidden();
        $this->postJson('/api/v1/admin/coupons', ['code' => 'STAFF', 'type' => 'fixed', 'value' => 5])->assertForbidden();
        $this->putJson("/api/v1/admin/coupons/{$coupon->id}", ['value' => 90])->assertForbidden();
        $this->deleteJson("/api/v1/admin/coupons/{$coupon->id}")->assertForbidden();

        $this->actingAsRole('customer');
        $this->getJson('/api/v1/admin/coupons')->assertForbidden();
    }

    public function test_percent_and_fixed_codes_lower_the_total(): void
    {
        $this->coupon(['code' => 'SAVE10']);
        $this->coupon(['code' => 'TENOFF', 'type' => Coupon::FIXED, 'value' => 10]);
        $this->coupon(['code' => 'HALF', 'value' => 50, 'max_discount' => 30]);

        // 2 x $100 = $200, 10% = $20 off, + $2 delivery
        $this->quote(' save10 ', 2)
            ->assertOk()
            ->assertJsonPath('data.discount', 20)
            ->assertJsonPath('data.coupon.code', 'SAVE10')
            ->assertJsonPath('data.coupon.label', '10% off')
            ->assertJsonPath('data.total', 182);

        $this->quote('TENOFF')->assertJsonPath('data.discount', 10)->assertJsonPath('data.total', 92);
        // 50% of $100 = $50, capped at $30
        $this->quote('HALF')->assertJsonPath('data.discount', 30);
        // No code: no discount
        $this->quote(null)->assertJsonPath('data.discount', 0)->assertJsonPath('data.coupon', null);
    }

    public function test_free_delivery_code(): void
    {
        $this->coupon(['code' => 'SHIPFREE', 'type' => Coupon::FIXED, 'value' => 0, 'free_shipping' => true]);

        $this->quote('SHIPFREE')
            ->assertJsonPath('data.discount', 0)
            ->assertJsonPath('data.shipping_fee', 0)
            ->assertJsonPath('data.total', 100)
            ->assertJsonPath('data.coupon.label', 'free delivery');
    }

    public function test_codes_that_cannot_be_used(): void
    {
        $this->coupon(['code' => 'OFF', 'is_active' => false]);
        $this->coupon(['code' => 'LATER', 'starts_at' => now()->addDay()]);
        $this->coupon(['code' => 'OLD', 'ends_at' => now()->subMinute()]);
        $this->coupon(['code' => 'BIGCART', 'min_subtotal' => 150]);
        // $100 off a $100 item + free delivery = $0: not allowed
        $this->coupon(['code' => 'FREE', 'type' => Coupon::FIXED, 'value' => 100, 'free_shipping' => true]);

        $this->quote('NOPE')->assertUnprocessable()->assertJsonPath('errors.coupon_code.0', 'This code is not valid.');
        $this->quote('OFF')->assertJsonPath('errors.coupon_code.0', 'This code is not valid.');
        $this->quote('LATER')->assertJsonValidationErrors('coupon_code');
        $this->quote('OLD')->assertJsonPath('errors.coupon_code.0', 'This code has expired.');
        $this->quote('BIGCART')->assertJsonPath('errors.coupon_code.0', 'Spend at least $150.00 on items to use this code.');
        $this->quote('BIGCART', 2)->assertOk();
        $this->quote('FREE')->assertJsonPath('errors.coupon_code.0', "This code can't make the order free.");
    }

    public function test_the_order_keeps_the_code_and_the_khqr_asks_the_lower_amount(): void
    {
        $coupon = $this->coupon(['code' => 'TEST', 'type' => Coupon::FIXED, 'value' => 99.99, 'free_shipping' => true]);
        $user = $this->actingAsRole('customer');

        // A $0.01 test payment
        $this->place($user, 'test')
            ->assertCreated()
            ->assertJsonPath('data.discount', 99.99)
            ->assertJsonPath('data.coupon_code', 'TEST')
            ->assertJsonPath('data.total', 0.01)
            ->assertJsonPath('data.payment_amount', 0.01)
            ->assertJsonPath('data.payment_currency', 'USD');

        $this->assertSame($coupon->id, Order::sole()->coupon_id);
    }

    public function test_usage_limits_count_orders_and_cancelled_orders_give_the_use_back(): void
    {
        $this->coupon(['code' => 'ONCE', 'usage_limit' => 2, 'per_customer_limit' => 1]);
        $dara = $this->actingAsRole('customer');

        $first = $this->place($dara, 'ONCE')->assertCreated()->json('data.number');
        $this->place($dara, 'ONCE')->assertJsonPath('errors.coupon_code.0', 'You have already used this code.');

        $sok = $this->actingAsRole('customer');
        $this->place($sok, 'ONCE')->assertCreated();

        $vibol = $this->actingAsRole('customer');
        $this->place($vibol, 'ONCE')->assertJsonPath('errors.coupon_code.0', 'This code has been fully used.');

        // Dara cancels: one use comes back, Vibol can use it now
        Sanctum::actingAs($dara);
        $this->postJson("/api/v1/orders/{$first}/cancel")->assertOk();
        Sanctum::actingAs($vibol);
        $this->place($vibol, 'ONCE')->assertCreated();

        $this->actingAsRole('admin');
        $this->getJson('/api/v1/admin/coupons')->assertJsonPath('data.0.uses', 2)->assertJsonPath('data.0.status', 'used_up');
    }

    public function test_a_used_code_is_kept_and_can_only_be_turned_off(): void
    {
        $coupon = $this->coupon();
        $this->place($this->actingAsRole('customer'), 'SAVE10')->assertCreated();

        $this->actingAsRole('admin');
        $this->deleteJson("/api/v1/admin/coupons/{$coupon->id}")->assertStatus(409);
        $this->putJson("/api/v1/admin/coupons/{$coupon->id}", ['is_active' => false])->assertOk();
        $this->assertSame('SAVE10', Order::sole()->coupon_code);
    }

    public function test_the_home_page_switch_is_saved_and_shows_the_code(): void
    {
        $this->actingAsRole('admin');
        $coupon = $this->coupon();

        $this->getJson('/api/v1/coupons/promo')->assertOk()->assertJsonPath('data', null);
        $this->putJson("/api/v1/admin/coupons/{$coupon->id}", ['show_on_home' => true])
            ->assertOk()->assertJsonPath('data.show_on_home', true);
        $this->getJson('/api/v1/coupons/promo')->assertOk()->assertJsonPath('data.code', 'SAVE10');
    }
}
