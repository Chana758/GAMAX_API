<?php

namespace Tests\Feature;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithCatalog;
use Tests\Feature\Concerns\InteractsWithOrders;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase, InteractsWithCatalog, InteractsWithOrders;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    /** A new customer orders one item. Returns the order number. */
    private function placeOrder(Product $product): string
    {
        $customer = $this->actingAsRole('customer');
        $address = $this->makeAddress($customer);

        return $this->postJson('/api/v1/orders', $this->checkout(
            $address->id,
            [[$this->firstVariantId($product), 1]],
            ['payment_method' => 'khqr'],
        ))->assertCreated()->json('data.number');
    }

    public function test_only_staff_can_open_the_dashboard(): void
    {
        $this->getJson('/api/v1/admin/dashboard')->assertUnauthorized();

        $this->actingAsRole('customer');
        $this->getJson('/api/v1/admin/dashboard')->assertForbidden();
    }

    public function test_kpi_totals(): void
    {
        $product = $this->makeProduct();
        $this->makeProduct([], [['price' => 50, 'stock_quantity' => 0]]);                     // out of stock
        $this->makeProduct(['is_active' => false], [['price' => 50, 'stock_quantity' => 0]]); // hidden: not counted

        $kept = $this->placeOrder($product);
        $cancelled = $this->placeOrder($product);
        $this->postJson("/api/v1/orders/{$cancelled}/cancel")->assertOk();

        $this->actingAsRole('staff');
        $this->postJson("/api/v1/admin/orders/{$kept}/payments", ['method' => 'cash', 'amount' => 100])
            ->assertCreated();

        $totals = $this->getJson('/api/v1/admin/dashboard')->assertOk()->json('data.totals');

        $this->assertEquals(100, $totals['revenue']);     // money received
        $this->assertSame(1, $totals['orders']);          // the cancelled one doesn't count
        $this->assertSame(2, $totals['customers']);       // staff is not a customer
        $this->assertSame(1, $totals['out_of_stock']);
    }
}