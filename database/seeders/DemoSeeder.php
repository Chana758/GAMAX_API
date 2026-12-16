<?php

namespace Database\Seeders;

use App\Models\Address;
use App\Models\Brand;
use App\Models\Category;
use App\Models\ContactMessage;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductQuestion;
use App\Models\ProductVariant;
use App\Models\Review;
use App\Models\User;
use App\Support\ShopRules;
use App\Support\ShopSettings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Portfolio demo: a catalog, people and a month of orders, all invented.
 * Runs when the demo server starts (deploy/render/start.sh) and does nothing once
 * there are products, so never run it on a real shop.
 *
 * php artisan db:seed --class=DemoSeeder
 */
class DemoSeeder extends Seeder
{
    private const CATEGORIES = [
        'Graphic Cards' => 'graphic-cards',
        'Laptop'        => 'laptops',
        'Monitors'      => 'monitors',
        'Power Supply'  => 'power-supply',
    ];

    /** [name, province, address] */
    private const PEOPLE = [
        ['Sok Dara', 'Phnom Penh', 'Demo House 12, Street 271, Toul Tompoung'],
        ['Chan Sophea', 'Siem Reap', 'Demo House 8, Street 6, Svay Dangkum'],
        ['Kim Rithy', 'Battambang', 'Demo House 45, Street 3, Svay Por'],
        ['Lim Bopha', 'Phnom Penh', 'Demo House 77, Street 598, Toul Kork'],
        ['Heng Vuthy', 'Kampong Cham', 'Demo House 21, Preah Monivong Street'],
        ['Nuon Srey Leak', 'Kandal', 'Demo House 3, National Road 2, Ta Khmao'],
    ];

    public function run(): void
    {
        $this->call([RolePermissionSeeder::class, BannerSeeder::class]);

        DB::transaction(function () {
            // No model events: nobody is emailed about invented orders
            Model::withoutEvents(function () {
                $accounts = $this->accounts();

                if (Product::exists()) {
                    return;
                }

                $this->catalog();
                $this->coupon();
                $this->orders($accounts['customer'], $accounts['staff']);
                $this->talk($accounts['customer'], $accounts['staff']);

                // No Bakong token on the demo: nobody can send real money
                ShopSettings::save(['payment_methods' => ['cod']]);
            });
        });
    }

    /** Public demo logins (staff, customer), and a private admin when ADMIN_PASSWORD is set. */
    private function accounts(): array
    {
        $make = function (string $role, string $email, string $name, string $password): User {
            $user = User::findByEmail($email) ?? new User(['email' => $email]);
            $user->fill(['name' => $name, 'password' => $password, 'is_active' => true]);
            $user->email_verified_at ??= now();
            $user->save();
            $user->syncRoles([$role]);

            return $user;
        };

        if (filled(config('shop.admin_password'))) {
            $make('admin', config('shop.admin_email'), 'GAMMAX Admin', config('shop.admin_password'));
        }

        return [
            'staff'    => $make('staff', config('shop.demo.staff_email'), 'Demo Staff', config('shop.demo.password')),
            'customer' => $make('customer', config('shop.demo.customer_email'), 'Demo Customer', config('shop.demo.password')),
        ];
    }

    private function catalog(): void
    {
        $categories = [];
        foreach (array_keys(self::CATEGORIES) as $i => $name) {
            $categories[$name] = Category::firstOrCreate(['slug' => self::CATEGORIES[$name]], ['name' => $name, 'sort_order' => $i + 1])->id;
        }

        $products = json_decode(file_get_contents(database_path('seeders/demo/catalog.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($products as $row) {
            $product = Product::create([
                'category_id' => $categories[$row['category']],
                'brand_id'    => Brand::findOrCreateByName($row['brand'])->id,
                'slug'        => Str::slug($row['name']),
                'is_active'   => true,
            ] + array_intersect_key($row, array_flip(['name', 'series', 'image', 'description', 'is_featured'])));

            foreach ($row['variants'] as $n => $variant) {
                $product->variants()->create($variant + [
                    'sku'      => 'DEMO-' . str_pad((string) $product->id, 3, '0', STR_PAD_LEFT) . '-' . ($n + 1),
                    'in_stock' => $variant['stock_quantity'] > 0,
                ]);
            }
        }
    }

    private function coupon(): void
    {
        Coupon::create([
            'code' => 'DEMO10', 'description' => 'Portfolio demo', 'type' => Coupon::PERCENT, 'value' => 10,
            'max_discount' => 50, 'is_active' => true, 'show_on_home' => true,
        ]);
    }

    /** 32 orders over the last 30 days: old ones delivered, new ones still to call, pack or ship. */
    private function orders(User $demo, User $staff): void
    {
        mt_srand(2026); // the same demo every time

        $people = [];
        foreach (self::PEOPLE as $i => [$name, $province, $address]) {
            $user = User::create([
                'name' => $name, 'email' => Str::slug($name, '.') . '@example.com', 'password' => Str::random(40), 'is_active' => true,
            ]);
            $user->syncRoles(['customer']);
            $people[] = [$user, $province, $address, '0120000' . str_pad((string) $i, 2, '0', STR_PAD_LEFT)];
        }
        $people[] = [$demo, 'Phnom Penh', 'Demo House 1, Street 2004, Sen Sok', '012000099'];

        Address::create([
            'user_id' => $demo->id, 'label' => 'Home', 'full_name' => $demo->name, 'phone' => '012000099',
            'province' => 'Phnom Penh', 'address' => 'Demo House 1, Street 2004, Sen Sok', 'is_default' => true,
        ]);

        $variants = ProductVariant::with('product')->where('in_stock', true)->orderBy('id')->get();

        for ($n = 0; $n < 32; $n++) {
            $age = 30 - $n * 30 / 32; // days ago
            $placed = now()->subMinutes((int) round($age * 1440) - mt_rand(0, 300));
            if ($placed->isFuture()) {
                $placed = now()->subMinutes(20);
            }
            [$user, $province, $address, $phone] = $people[$n % count($people)];
            $cod = $n % 5 < 2;

            $status = match (true) {
                $n % 11 === 7 => Order::CANCELLED,
                $age > 6      => Order::DELIVERED,
                $age > 4      => Order::SHIPPED,
                $age > 2.5    => Order::PROCESSING,
                $age > 1.5    => Order::CONFIRMED,
                default       => $cod ? Order::PENDING_CONFIRMATION : Order::CONFIRMED,
            };

            $this->order($user, $staff, $variants->random(mt_rand(1, 10) > 7 ? 2 : 1, true), $placed, $status, $cod, $province, $address, $phone);
        }
    }

    private function order(User $user, User $staff, $variants, Carbon $placed, string $status, bool $cod, string $province, string $address, string $phone): void
    {
        $method = $cod ? 'cod' : 'khqr';
        $items = $variants->sum(fn ($v) => ShopRules::cents($v->price));
        $shipping = ShopRules::shippingFeeCents($items, $province, $method);
        $codFee = ShopRules::codFeeCents($method, $province);
        $total = ShopRules::dollars($items + $shipping + $codFee);

        $cancelled = $status === Order::CANCELLED;
        $reached = fn (string ...$in) => in_array($status, $in, true);
        $at = fn (int $hours) => $placed->copy()->addHours($hours)->min(now());
        $paid = ! $cancelled && ($cod ? $status === Order::DELIVERED : true);
        $paidAt = $paid ? ($cod ? $at(70) : $placed->copy()->addMinutes(4)->min(now())) : null;

        $order = new Order([
            'number'         => 'GMX-' . $placed->format('ymd') . '-' . $this->code(),
            'user_id'        => $user->id,
            'status'         => $status,
            'payment_method' => $method,
            'payment_status' => $paid ? Order::PAYMENT_PAID : Order::PAYMENT_UNPAID,
            'ship_name'      => $user->name,
            'ship_phone'     => $phone,
            'ship_email'     => $user->email,
            'ship_province'  => $province,
            'ship_address'   => $address,
            'subtotal'       => ShopRules::dollars($items),
            'discount'       => 0,
            'shipping_fee'   => ShopRules::dollars($shipping),
            'cod_fee'        => ShopRules::dollars($codFee),
            'total'          => $total,
            'amount_paid'    => $paid ? $total : 0,
            'payment_amount'   => $cod ? null : $total,
            'payment_currency' => $cod ? null : 'USD',
            'paid_at'        => $paidAt,
            'confirmed_at'   => $cancelled || $status === Order::PENDING_CONFIRMATION ? null : $at(1),
            'shipped_at'     => $reached(Order::SHIPPED, Order::DELIVERED) ? $at(24) : null,
            'delivered_at'   => $reached(Order::DELIVERED) ? $at(70) : null,
            'cancelled_at'   => $cancelled ? $at(5) : null,
            'cancelled_by'   => $cancelled ? 'customer' : null,
            'cancel_reason'  => $cancelled ? 'Ordered the wrong model.' : null,
        ]);
        $order->created_at = $placed;
        $order->save();

        foreach ($variants as $v) {
            $order->items()->create([
                'product_id' => $v->product_id, 'product_variant_id' => $v->id, 'product_name' => $v->product->name,
                'variant_title' => $v->title, 'sku' => $v->sku, 'config' => $v->config, 'image' => $v->product->image,
                'unit_price' => $v->price, 'quantity' => 1, 'line_total' => $v->price,
            ]);
        }

        if ($paid) {
            $payment = $order->payments()->make([
                'type' => Payment::TYPE_PAYMENT, 'method' => $method, 'provider' => Payment::providerFor($method),
                'reference' => 'DEMO-' . $order->id, 'amount' => $total, 'currency' => 'USD', 'amount_received' => $total,
                'source' => $cod ? Payment::SOURCE_STAFF : Payment::SOURCE_SYSTEM,
                'note' => $cod ? 'Collected on delivery' : 'Demo payment', 'recorded_by' => $cod ? $staff->id : null,
            ]);
            $payment->created_at = $paidAt;
            $payment->save();
        }
    }

    /** Reviews from people who received the product, questions, and one contact message. */
    private function talk(User $demo, User $staff): void
    {
        $comments = [
            [5, 'Works perfectly', 'Arrived well packed and works exactly as described.'],
            [4, 'Good value', 'Very good for the price. Delivery took two days.'],
            [5, null, 'The shop called before shipping and answered all my questions.'],
            [4, 'Happy with it', 'Quiet, fast and easy to install. Would buy again.'],
        ];

        $delivered = Order::with('items')->where('status', Order::DELIVERED)->where('user_id', '!=', $demo->id)->orderBy('id')->get();
        $n = 0;
        foreach ($delivered as $order) {
            [$rating, $title, $comment] = $comments[$n++ % count($comments)];
            Review::firstOrCreate(
                ['product_id' => $order->items[0]->product_id, 'user_id' => $order->user_id],
                ['rating' => $rating, 'title' => $title, 'comment' => $comment, 'is_visible' => true]
            );
        }

        $product = Product::where('slug', 'nvidia-geforce-rtx-4090')->firstOrFail();
        $asked = ProductQuestion::create(['product_id' => $product->id, 'user_id' => $demo->id, 'question' => 'Is an 850W power supply enough for this card?']);
        $asked->forceFill([
            'answer' => 'Yes, 850W is the recommended minimum. We suggest 1000W if you overclock.',
            'answered_by' => $staff->id, 'answered_at' => now(), 'is_visible' => true,
        ])->save();
        ProductQuestion::create(['product_id' => $product->id, 'user_id' => $delivered[0]->user_id, 'question' => 'Do you install the card if I bring my PC to the shop?']);

        ContactMessage::create([
            'name' => 'Sok Dara', 'email' => 'sok.dara@example.com', 'message' => 'Hello, can you build a full gaming PC for about $1,500?', 'user_id' => $delivered[0]->user_id,
        ]);
    }

    private function code(): string
    {
        $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

        return implode('', array_map(fn () => $alphabet[mt_rand(0, strlen($alphabet) - 1)], range(1, 4)));
    }
}
