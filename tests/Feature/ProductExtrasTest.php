<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\ProductQuestion;
use App\Models\ProductVariant;
use App\Models\StockAlert;
use App\Models\User;
use App\Notifications\BackInStock;
use App\Notifications\QuestionAnswered;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\InteractsWithCatalog;
use Tests\Feature\Concerns\InteractsWithOrders;
use Tests\TestCase;

/** Product page: real reviews (buyers only), questions answered by staff, back-in-stock emails. */
class ProductExtrasTest extends TestCase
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
            'app.frontend_url'               => 'https://gammax.example',
            'telegram.bot_token'             => null,
        ]);
    }

    /** A customer who ordered the product; delivered = true marks the order delivered */
    private function buyer($product, bool $delivered = true): User
    {
        $user = $this->actingAsRole('customer');
        $address = $this->makeAddress($user);
        $this->postJson('/api/v1/orders', $this->checkout($address->id, [[$this->firstVariantId($product), 1]]))->assertSuccessful();
        if ($delivered) {
            Order::where('user_id', $user->id)->update(['status' => Order::DELIVERED]);
        }

        return $user;
    }

    public function test_only_a_customer_who_received_the_product_can_review_it(): void
    {
        $product = $this->makeProduct();

        $this->actingAsRole('customer');
        $this->postJson("/api/v1/products/{$product->slug}/reviews", ['rating' => 5, 'comment' => 'Great card, very quiet.'])
            ->assertForbidden();

        $this->buyer($product, delivered: false);
        $this->postJson("/api/v1/products/{$product->slug}/reviews", ['rating' => 5, 'comment' => 'Great card, very quiet.'])
            ->assertForbidden();

        $this->buyer($product);
        $this->getJson("/api/v1/products/{$product->slug}/reviews")->assertJsonPath('me.can_review', true);
        $this->postJson("/api/v1/products/{$product->slug}/reviews", ['rating' => 4, 'title' => 'Good', 'comment' => 'Great card, very quiet.'])
            ->assertCreated()
            ->assertJsonPath('data.verified', true);

        // Writing again edits the same review
        $this->postJson("/api/v1/products/{$product->slug}/reviews", ['rating' => 5, 'comment' => 'Even better after a month.'])
            ->assertOk();

        $this->getJson("/api/v1/products/{$product->slug}/reviews")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('summary.count', 1)
            ->assertJsonPath('summary.average', 5)
            ->assertJsonPath('data.0.comment', 'Even better after a month.');

        $this->getJson("/api/v1/products/{$product->slug}")
            ->assertJsonPath('data.reviews_count', 1)
            ->assertJsonPath('data.rating', 5);
    }

    public function test_staff_can_hide_a_review_and_it_stops_counting(): void
    {
        $product = $this->makeProduct();
        $this->buyer($product);
        $this->postJson("/api/v1/products/{$product->slug}/reviews", ['rating' => 1, 'comment' => 'Spam spam spam spam'])->assertCreated();
        $id = $this->getJson("/api/v1/products/{$product->slug}/reviews")->json('data.0.id');

        $this->actingAsRole('staff');
        $this->patchJson("/api/v1/admin/reviews/{$id}", ['is_visible' => false])->assertOk();
        $this->deleteJson("/api/v1/admin/reviews/{$id}")->assertForbidden(); // delete is admin-only

        $this->getJson("/api/v1/products/{$product->slug}/reviews")->assertJsonPath('summary.count', 0)->assertJsonCount(0, 'data');

        $this->actingAsRole('admin');
        $this->deleteJson("/api/v1/admin/reviews/{$id}")->assertOk();
    }

    public function test_questions_show_only_after_staff_answer_and_the_customer_is_told(): void
    {
        $product = $this->makeProduct();
        $asker = $this->actingAsRole('customer');

        $this->postJson("/api/v1/products/{$product->slug}/questions", ['question' => 'Does it fit a mini ITX case?'])->assertCreated();

        // Not public yet, but the asker sees it as waiting
        $this->getJson("/api/v1/products/{$product->slug}/questions")
            ->assertJsonCount(0, 'data')
            ->assertJsonCount(1, 'waiting');

        $question = ProductQuestion::firstOrFail();
        $this->actingAsRole('staff');
        $this->getJson('/api/v1/admin/questions')->assertJsonPath('meta.waiting', 1);
        $this->patchJson("/api/v1/admin/questions/{$question->id}", ['answer' => 'Yes, it is 2-slot and 240 mm long.'])->assertOk();

        Notification::assertSentTo($asker, QuestionAnswered::class);

        $this->getJson("/api/v1/products/{$product->slug}/questions")
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.answer', 'Yes, it is 2-slot and 240 mm long.');
    }

    public function test_notify_me_emails_once_when_the_option_is_back(): void
    {
        $product = $this->makeProduct([], [['price' => 100, 'stock_quantity' => 0]]);
        $variant = ProductVariant::where('product_id', $product->id)->firstOrFail();

        $this->postJson("/api/v1/products/{$product->slug}/stock-alerts", ['email' => 'Dara@Example.com', 'variant_id' => $variant->id])
            ->assertCreated();
        $this->assertDatabaseHas('stock_alerts', ['email' => 'dara@example.com', 'notified_at' => null]);

        $variant->update(['stock_quantity' => 3, 'in_stock' => true]);

        Notification::assertSentOnDemand(BackInStock::class);
        $this->assertNotNull(StockAlert::first()->notified_at);

        // In stock now: nothing to wait for
        $this->postJson("/api/v1/products/{$product->slug}/stock-alerts", ['email' => 'dara@example.com', 'variant_id' => $variant->id])
            ->assertOk()
            ->assertJsonPath('data.waiting', 0);
    }

    public function test_guests_cannot_write_reviews_or_questions(): void
    {
        $product = $this->makeProduct();
        $this->postJson("/api/v1/products/{$product->slug}/reviews", ['rating' => 5, 'comment' => 'Nice nice nice'])->assertUnauthorized();
        $this->postJson("/api/v1/products/{$product->slug}/questions", ['question' => 'Is it new or used?'])->assertUnauthorized();
        $this->getJson("/api/v1/products/{$product->slug}/reviews")->assertOk()->assertJsonPath('me', null);
    }
}
