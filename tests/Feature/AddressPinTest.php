<?php

namespace Tests\Feature;

use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithCatalog;
use Tests\Feature\Concerns\InteractsWithOrders;
use Tests\TestCase;

/** The customer can pin the delivery spot on a map; the pin goes onto the order with the address. */
class AddressPinTest extends TestCase
{
    use RefreshDatabase, InteractsWithCatalog, InteractsWithOrders;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    private function form(array $overrides = []): array
    {
        return $overrides + [
            'label'     => 'Home',
            'full_name' => 'Sok Dara',
            'phone'     => '012345678',
            'province'  => 'Phnom Penh',
            'address'   => '#12, St 271, Sangkat Tuol Tumpung, Khan Chamkarmon',
        ];
    }

    public function test_the_pin_is_saved_and_copied_onto_the_order(): void
    {
        $this->actingAsRole('customer');

        $id = $this->postJson('/api/v1/addresses', $this->form(['latitude' => 11.5449123, 'longitude' => 104.8921456]))
            ->assertCreated()
            ->assertJsonPath('data.latitude', 11.5449123)
            ->assertJsonPath('data.longitude', 104.8921456)
            ->assertJsonPath('data.map_url', 'https://www.google.com/maps/search/?api=1&query=11.5449123,104.8921456')
            ->json('data.id');

        $variant = $this->firstVariantId($this->makeProduct([], [['price' => 10, 'stock_quantity' => 3]]));
        $number = $this->postJson('/api/v1/orders', $this->checkout($id, [[$variant, 1]]))
            ->assertCreated()
            ->assertJsonPath('data.shipping.latitude', 11.5449123)
            ->assertJsonPath('data.shipping.map_url', 'https://www.google.com/maps/search/?api=1&query=11.5449123,104.8921456')
            ->json('data.number');

        // Moving the pin later does not change an order already placed
        $this->putJson("/api/v1/addresses/{$id}", $this->form(['latitude' => 13.3671, 'longitude' => 103.8448]))->assertOk();
        $this->assertEquals(11.5449123, Order::where('number', $number)->value('ship_latitude'));
    }

    public function test_the_pin_is_optional_and_can_be_removed(): void
    {
        $this->actingAsRole('customer');

        $id = $this->postJson('/api/v1/addresses', $this->form())
            ->assertCreated()
            ->assertJsonPath('data.latitude', null)
            ->assertJsonPath('data.map_url', null)
            ->json('data.id');

        $this->putJson("/api/v1/addresses/{$id}", $this->form(['latitude' => 11.55, 'longitude' => 104.9]))
            ->assertOk()
            ->assertJsonPath('data.latitude', 11.55);

        $this->putJson("/api/v1/addresses/{$id}", $this->form(['latitude' => null, 'longitude' => null]))
            ->assertOk()
            ->assertJsonPath('data.latitude', null)
            ->assertJsonPath('data.longitude', null);
    }

    public function test_a_pin_outside_cambodia_or_half_a_pin_is_refused(): void
    {
        $this->actingAsRole('customer');

        // Bangkok
        $this->postJson('/api/v1/addresses', $this->form(['latitude' => 13.7563, 'longitude' => 100.5018]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('longitude');

        $this->postJson('/api/v1/addresses', $this->form(['latitude' => 11.55]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('longitude');

        $this->postJson('/api/v1/addresses', $this->form(['latitude' => 'abc', 'longitude' => 104.9]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('latitude');
    }
}
