<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithCatalog;
use Tests\Feature\Concerns\InteractsWithOrders;
use Tests\TestCase;

/** Admin > Settings: delivery, orders, shop info and promises change the shop without code. */
class ShopSettingsTest extends TestCase
{
    use RefreshDatabase, InteractsWithCatalog, InteractsWithOrders;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    private function zones(float $capitalFee): array
    {
        return [
            'capital' => ['shipping_fee' => $capitalFee, 'cod_fee' => 0, 'delivery_days' => '1-2'],
            'near'    => ['shipping_fee' => 3, 'cod_fee' => 1, 'delivery_days' => '2-4'],
            'mid'     => ['shipping_fee' => 5, 'cod_fee' => 2, 'delivery_days' => '3-5'],
            'far'     => ['shipping_fee' => 7, 'cod_fee' => 3, 'delivery_days' => '4-6'],
        ];
    }

    public function test_the_admin_changes_delivery_fees_and_checkout_uses_them(): void
    {
        $this->actingAsRole('admin');
        $this->putJson('/api/v1/admin/settings/shop', ['zones' => $this->zones(4.5), 'free_shipping_over' => 0])
            ->assertOk()
            ->assertJsonPath('data.zones.capital.shipping_fee', 4.5);

        $this->getJson('/api/v1/settings')->assertJsonPath('data.free_shipping_over', 0);

        $customer = $this->actingAsRole('customer');
        $product = $this->makeProduct([], [['price' => 20]]);
        $this->postJson('/api/v1/orders/quote', $this->checkout($this->makeAddress($customer)->id, [[$this->firstVariantId($product), 1]]))
            ->assertOk()
            ->assertJsonPath('data.shipping_fee', 4.5);
    }

    public function test_shop_info_and_promises_reach_the_storefront(): void
    {
        $this->actingAsRole('admin');
        $this->putJson('/api/v1/admin/settings/shop', [
            'contact' => ['email' => 'shop@example.com', 'phone' => '012 345 678', 'address' => 'St 271, Phnom Penh', 'hours' => '9 AM – 6 PM', 'facebook' => null, 'telegram' => 'https://t.me/gammax'],
            'policy'  => ['warranty' => '2 years.', 'warranty_short' => '2-year warranty.', 'return_days' => 14, 'pc_setup' => 'Free setup.', 'inspect' => 'Check it first.', 'refund_if_shop_cancels' => 'Full refund.'],
        ])->assertOk();

        $this->getJson('/api/v1/settings')
            ->assertJsonPath('data.contact.phone', '012 345 678')
            ->assertJsonPath('data.contact.telegram', 'https://t.me/gammax')
            ->assertJsonPath('data.policy.return_days', 14)
            ->assertJsonPath('data.policy.warranty', '2 years.');
    }

    public function test_orders_rules_and_province_zones(): void
    {
        $this->actingAsRole('admin');
        $zones = array_fill_keys(\App\Support\ShopSettings::provinceNames(), 'far');
        $zones['Phnom Penh'] = 'capital';

        $this->putJson('/api/v1/admin/settings/shop', [
            'provinces'              => $zones,
            'cod_excluded_provinces' => ['Mondulkiri'],
            'payment_methods'        => ['cod', 'khqr'],
            'max_quantity_per_item'  => 3,
            'khqr'                   => ['pay_within_hours' => 12],
        ])->assertOk()
            ->assertJsonPath('data.payment_methods', ['khqr', 'cod'])
            ->assertJsonPath('data.provinces.Kandal', 'far');

        $settings = $this->getJson('/api/v1/settings')->json('data');
        $this->assertSame(3, $settings['max_quantity_per_item']);
        $this->assertSame(12, $settings['khqr']['pay_within_hours']);
        $mondulkiri = collect($settings['provinces'])->firstWhere('name', 'Mondulkiri');
        $this->assertFalse($mondulkiri['cod_allowed']);
    }

    public function test_mistakes_are_refused_and_only_admins_use_settings(): void
    {
        $this->actingAsRole('admin');
        $this->putJson('/api/v1/admin/settings/shop', ['payment_methods' => []])->assertStatus(422);
        $this->putJson('/api/v1/admin/settings/shop', ['zones' => ['capital' => ['shipping_fee' => 2, 'cod_fee' => 0, 'delivery_days' => '1-3']]])->assertStatus(422);
        $this->putJson('/api/v1/admin/settings/shop', ['provinces' => ['Phnom Penh' => 'capital']])->assertStatus(422);
        $this->putJson('/api/v1/admin/settings/shop', ['zones' => $this->zones(2) + []] + ['contact' => ['email' => 'not-an-email']])->assertStatus(422);

        $this->actingAsRole('staff');
        $this->getJson('/api/v1/admin/settings/shop')->assertForbidden();
        $this->putJson('/api/v1/admin/settings/shop', ['max_addresses' => 5])->assertForbidden();
    }
}