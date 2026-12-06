<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteractsWithCatalog;
use Tests\TestCase;

class SitemapTest extends TestCase
{
    use RefreshDatabase, InteractsWithCatalog;

    public function test_the_sitemap_lists_visible_products_with_storefront_links(): void
    {
        config(['app.frontend_url' => 'https://gammax.example']);
        $shown = $this->makeProduct(['slug' => 'rtx-4060']);
        $this->makeProduct(['slug' => 'hidden-one', 'is_active' => false]);

        $this->get('/sitemap.xml')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/xml; charset=UTF-8')
            ->assertSee('https://gammax.example/product/rtx-4060', false)
            ->assertDontSee('hidden-one', false);
    }
}
