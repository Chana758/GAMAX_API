<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** The portfolio demo (DemoSeeder, SHOP_DEMO). */
class DemoTest extends TestCase
{
    use RefreshDatabase;

    private function login(string $email): void
    {
        $token = $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'Demo12345'])->assertOk()->json('data.token');
        $this->app['auth']->forgetGuards();
        $this->withToken($token);
    }

    public function test_the_demo_fills_the_shop_once_and_tells_nobody(): void
    {
        Notification::fake();
        config(['shop.admin_password' => null]);

        $this->seed(DemoSeeder::class);
        $orders = Order::count();
        $this->seed(DemoSeeder::class); // the server wakes up again

        $this->assertSame($orders, Order::count());
        $this->assertSame(22, Product::count());
        $this->assertSame(0, User::role('admin')->count()); // no admin without ADMIN_PASSWORD
        Notification::assertNothingSent();

        $this->getJson('/api/v1/products')->assertOk()->assertJsonPath('meta.total', 22);
        $this->getJson('/api/v1/settings')->assertJsonPath('data.payment_methods', ['cod']);
        $this->getJson('/api/v1/coupons/promo')->assertJsonPath('data.code', 'DEMO10');

        // Every order adds up
        foreach (Order::with('items', 'payments')->get() as $order) {
            $this->assertEqualsWithDelta((float) $order->subtotal, (float) $order->items->sum('line_total'), 0.001);
            $this->assertEqualsWithDelta((float) $order->amount_paid, (float) $order->payments->sum('amount'), 0.001);
            $this->assertTrue($order->created_at->lte(now()));
        }
    }

    public function test_visitors_can_look_around_but_not_take_over_the_shared_accounts(): void
    {
        config(['shop.demo.enabled' => true]);
        $this->seed(DemoSeeder::class);

        $this->login('staff@gammax.demo');
        $this->getJson('/api/v1/admin/dashboard')->assertOk();
        $this->getJson('/api/v1/admin/orders')->assertOk();
        $this->getJson('/api/v1/admin/users')->assertForbidden();
        $this->putJson('/api/v1/profile/password', [
            'current_password' => 'Demo12345', 'password' => 'Mine12345', 'password_confirmation' => 'Mine12345',
        ])->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withoutToken();
        $this->login('customer@gammax.demo');
        $this->getJson('/api/v1/orders')->assertOk()->assertJsonPath('meta.total', fn ($n) => $n > 2);
        $this->putJson('/api/v1/profile', ['name' => 'X', 'email' => 'x@example.com'])->assertForbidden();
    }

    public function test_picture_links_of_the_demo_go_to_the_storefront(): void
    {
        config(['app.frontend_url' => 'https://shop.example']);

        $this->get('/images/pic1.png')->assertRedirect('https://shop.example/images/pic1.png');
        $this->get('/images/../../etc/passwd')->assertNotFound();
    }
}
