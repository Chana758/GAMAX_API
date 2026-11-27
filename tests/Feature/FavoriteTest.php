<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithCatalog;
use Tests\TestCase;

class FavoriteTest extends TestCase
{
    use RefreshDatabase, InteractsWithCatalog;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    public function test_guest_cannot_use_favorites(): void
    {
        $product = $this->makeProduct();

        $this->getJson('/api/v1/favorites')->assertUnauthorized();
        $this->postJson("/api/v1/favorites/{$product->id}")->assertUnauthorized();
        $this->deleteJson("/api/v1/favorites/{$product->id}")->assertUnauthorized();
    }

    public function test_customer_adds_a_favorite_only_once(): void
    {
        $user = $this->actingAsRole('customer');
        $product = $this->makeProduct();

        $this->postJson("/api/v1/favorites/{$product->id}")->assertOk();
        $this->postJson("/api/v1/favorites/{$product->id}")->assertOk();   // second click: still one row

        $this->assertSame(1, $user->favoriteProducts()->count());

        // Another customer's favorites are not listed
        User::factory()->create()->favoriteProducts()->attach($this->makeProduct()->id);

        $this->getJson('/api/v1/favorites')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $product->id);
    }

    public function test_customer_removes_a_favorite(): void
    {
        $user = $this->actingAsRole('customer');
        $product = $this->makeProduct();
        $user->favoriteProducts()->attach($product->id);

        $this->deleteJson("/api/v1/favorites/{$product->id}")->assertOk();

        $this->assertSame(0, $user->favoriteProducts()->count());
    }

    public function test_hidden_products_cannot_be_added_and_are_not_listed(): void
    {
        $user = $this->actingAsRole('customer');
        $hidden = $this->makeProduct(['is_active' => false]);

        $this->postJson("/api/v1/favorites/{$hidden->id}")->assertNotFound();

        $user->favoriteProducts()->attach($hidden->id);   // liked before admin hid it
        $this->getJson('/api/v1/favorites')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_unknown_product_returns_404(): void
    {
        $this->actingAsRole('customer');

        $this->postJson('/api/v1/favorites/999999')->assertNotFound();
    }
}