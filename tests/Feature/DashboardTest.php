<?php

namespace Tests\Feature;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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
    private function placeOrder(Product $product, string $method = 'khqr'): string
    {
        $customer = $this->actingAsRole('customer');
        $address = $this->makeAddress($customer);

        return $this->postJson('/api/v1/orders', $this->checkout(
            $address->id,
            [[$this->firstVariantId($product), 1]],
            ['payment_method' => $method],
        ))->assertCreated()->json('data.number');
    }

    /** At the given time: a customer orders, then staff record a payment */
    private function payAt(Product $product, Carbon $time, float $amount): void
    {
        $this->travelTo($time);
        $number = $this->placeOrder($product);

        $this->actingAsRole('staff');
        $this->postJson("/api/v1/admin/orders/{$number}/payments", ['method' => 'cash', 'amount' => $amount])
            ->assertCreated();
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

        $this->actingAsRole('admin');
        $this->postJson("/api/v1/admin/orders/{$kept}/payments", ['method' => 'cash', 'amount' => 100])
            ->assertCreated();

        $totals = $this->getJson('/api/v1/admin/dashboard')->assertOk()->json('data.totals');

        $this->assertEquals(100, $totals['revenue']);     // money received
        $this->assertSame(1, $totals['orders']);          // the cancelled one doesn't count
        $this->assertSame(2, $totals['customers']);       // staff is not a customer
        $this->assertSame(1, $totals['out_of_stock']);
    }

    public function test_status_chart_recent_orders_and_low_stock(): void
    {
        $product = $this->makeProduct([], [['price' => 100, 'stock_quantity' => 10]]);
        $this->makeProduct([], [['price' => 20, 'stock_quantity' => 2]]);   // low
        $this->makeProduct([], [['price' => 20, 'stock_quantity' => 0]]);   // sold out

        $first = $this->placeOrder($product);
        $second = $this->placeOrder($product);
        $this->postJson("/api/v1/orders/{$second}/cancel")->assertOk();

        $this->actingAsRole('staff');
        $data = $this->getJson('/api/v1/admin/dashboard')->assertOk()->json('data');

        // Pie chart: every order this month, cancelled ones too
        $counts = collect($data['order_status'])->pluck('count', 'status');
        $this->assertSame(2, $counts->sum());
        $this->assertSame(1, $counts['cancelled']);

        // Newest first, with the name from the delivery address
        $this->assertSame([$second, $first], array_column($data['recent_orders'], 'number'));
        $this->assertSame('Sok Dara', $data['recent_orders'][0]['customer']);

        // Lowest stock first. The main product (9 left) is not low.
        $this->assertSame([0, 2], array_column($data['low_stock'], 'stock'));
    }

    public function test_top_categories_and_payment_methods(): void
    {
        $gpu = $this->makeProduct(
            ['category_id' => $this->makeCategory(['name' => 'GPU', 'slug' => 'gpu'])->id],
            [['price' => 300]],
        );
        $ram = $this->makeProduct(
            ['category_id' => $this->makeCategory(['name' => 'RAM', 'slug' => 'ram'])->id],
            [['price' => 50]],
        );

        $this->placeOrder($gpu);
        $this->placeOrder($ram);
        $this->placeOrder($ram, 'cod');
        $cancelled = $this->placeOrder($gpu, 'cod');
        $this->postJson("/api/v1/orders/{$cancelled}/cancel")->assertOk();

        $this->actingAsRole('admin');
        $data = $this->getJson('/api/v1/admin/dashboard')->assertOk()->json('data');

        // GPU 300 first, RAM 50 + 50. The cancelled GPU order is not counted.
        $this->assertSame(['GPU', 'RAM'], array_column($data['top_categories'], 'name'));
        $this->assertEquals([300, 100], array_column($data['top_categories'], 'sales'));

        // 2 KHQR + 1 COD (the cancelled COD order is not counted)
        $methods = collect($data['payment_methods'])->pluck('orders', 'method');
        $this->assertSame(2, $methods['khqr']);
        $this->assertSame(1, $methods['cod']);
    }

    public function test_sales_chart_uses_cambodia_days_and_months(): void
    {
        $product = $this->makeProduct([], [['price' => 100, 'stock_quantity' => 20]]);
        $now = Carbon::parse('2026-11-27 10:00', 'Asia/Phnom_Penh');

        // 00:30 in Cambodia is still the day before in UTC: it must count as today
        $this->payAt($product, $now->copy()->setTime(0, 30), 40);
        $this->payAt($product, $now->copy()->subDay(), 25);
        $this->payAt($product, $now->copy()->subMonths(2), 60);

        $this->travelTo($now);
        $this->actingAsRole('admin');
        $sales = $this->getJson('/api/v1/admin/dashboard')->assertOk()->json('data.sales');

        $this->assertCount(7, $sales['week']);
        $this->assertCount(30, $sales['month']);
        $this->assertCount(12, $sales['year']);

        $this->assertEquals(40, $sales['week'][6]['revenue']);   // today (last item)
        $this->assertEquals(25, $sales['week'][5]['revenue']);   // yesterday
        $this->assertSame('27 Nov', $sales['month'][29]['label']);

        $this->assertSame('Nov', $sales['year'][11]['label']);
        $this->assertEquals(65, $sales['year'][11]['revenue']);  // November: 40 + 25
        $this->assertEquals(60, $sales['year'][9]['revenue']);   // September
    }
        public function test_staff_does_not_get_money_figures(): void
    {
        $this->actingAsRole('staff');

        $data = $this->getJson('/api/v1/admin/dashboard')->assertOk()->json('data');

        $this->assertFalse($data['can_see_money']);
        $this->assertNull($data['totals']['revenue']);
        $this->assertNull($data['sales']);
        $this->assertSame([], $data['top_categories']);

        // The rest of the dashboard still works for staff
        $this->assertArrayHasKey('orders', $data['totals']);
        $this->assertArrayHasKey('recent_orders', $data);
        $this->assertArrayHasKey('low_stock', $data);
    }
}