<?php

namespace Tests\Feature;

use App\Models\Banner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\InteractsWithCatalog;
use Tests\TestCase;

class BannerTest extends TestCase
{
    use InteractsWithCatalog, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    private function makeBanner(array $attributes = []): Banner
    {
        static $n = 0;
        $n++;

        return Banner::create($attributes + [
            'title'      => "Banner {$n}",
            'image'      => '/images/banners/graphics-cards.jpg',
            'sort_order' => (int) Banner::max('sort_order') + 1,
            'is_active'  => true,
        ]);
    }

    private function upload(): string
    {
        return $this->post('/api/v1/admin/uploads/image', [
            'image'  => UploadedFile::fake()->image('b.jpg', 1920, 800),
            'folder' => 'banners',
        ])->assertCreated()->json('data.path');
    }

    public function test_home_page_gets_only_live_banners_in_order(): void
    {
        $second = $this->makeBanner(['title' => 'Second', 'sort_order' => 2]);
        $first  = $this->makeBanner(['title' => 'First', 'sort_order' => 1]);
        $this->makeBanner(['title' => 'Hidden', 'is_active' => false]);
        $this->makeBanner(['title' => 'Later', 'starts_at' => now()->addDay()]);
        $this->makeBanner(['title' => 'Over', 'ends_at' => now()->subMinute()]);
        $this->makeBanner(['title' => 'Running', 'sort_order' => 3, 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay()]);

        $this->getJson('/api/v1/banners')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('data.1.id', $second->id)
            ->assertJsonPath('data.2.title', 'Running');
    }

    public function test_home_page_shows_at_most_five_banners(): void
    {
        foreach (range(1, Banner::MAX_VISIBLE + 2) as $i) {
            $this->makeBanner();
        }

        $this->getJson('/api/v1/banners')->assertOk()->assertJsonCount(Banner::MAX_VISIBLE, 'data');
    }

    public function test_a_scheduled_banner_appears_when_its_time_comes(): void
    {
        $this->makeBanner(['starts_at' => now()->addHour(), 'ends_at' => now()->addHours(3)]);

        $this->getJson('/api/v1/banners')->assertJsonCount(0, 'data');

        $this->travel(2)->hours();
        $this->getJson('/api/v1/banners')->assertJsonCount(1, 'data');

        $this->travel(2)->hours();
        $this->getJson('/api/v1/banners')->assertJsonCount(0, 'data');
    }

    public function test_admin_banner_crud(): void
    {
        $this->actingAsRole('admin');
        $this->makeBanner();

        $banner = $this->postJson('/api/v1/admin/banners', [
            'title'       => 'Build your *dream* PC',
            'badge'       => 'New',
            'button_text' => 'Start building',
            'link'        => '/build-pc',
            'image'       => '/images/banners/build-your-pc.jpg',
        ])->assertCreated()
            ->assertJsonPath('data.status', Banner::STATUS_LIVE)
            ->assertJsonPath('data.sort_order', 2) // added after the existing one
            ->json('data');

        $this->getJson('/api/v1/admin/banners')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("/api/v1/admin/banners/{$banner['id']}")->assertOk()->assertJsonPath('data.link', '/build-pc');

        $this->patchJson("/api/v1/admin/banners/{$banner['id']}", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.status', Banner::STATUS_HIDDEN)
            ->assertJsonPath('data.title', 'Build your *dream* PC'); // fields not sent stay the same

        $this->deleteJson("/api/v1/admin/banners/{$banner['id']}")->assertOk();
        $this->assertDatabaseMissing('banners', ['id' => $banner['id']]);
    }

    public function test_banner_validation(): void
    {
        $this->actingAsRole('admin');

        $this->postJson('/api/v1/admin/banners', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['title', 'image']);

        $this->postJson('/api/v1/admin/banners', [
            'title' => 'Bad',
            'image' => 'https://example.com/a.jpg',
            'link'  => '//evil.example.com',
        ])->assertUnprocessable()->assertJsonValidationErrors(['image', 'link']);

        $this->postJson('/api/v1/admin/banners', [
            'title'     => 'Backwards',
            'image'     => '/images/banners/gaming-laptops.jpg',
            'starts_at' => now()->addDays(2)->toIso8601String(),
            'ends_at'   => now()->addDay()->toIso8601String(),
        ])->assertUnprocessable()->assertJsonValidationErrors('ends_at');

        // On update the saved start is compared with the new end
        $banner = $this->makeBanner(['starts_at' => now()->addDays(5)]);
        $this->patchJson("/api/v1/admin/banners/{$banner->id}", ['ends_at' => now()->addDays(4)->toIso8601String()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ends_at');
    }

    public function test_dates_with_an_offset_are_saved_at_the_right_moment(): void
    {
        $this->actingAsRole('admin');
        $this->travelTo('2026-12-01 00:00:00'); // UTC

        $banner = $this->makeBanner();
        // 09:00 in Phnom Penh is 02:00 UTC
        $this->patchJson("/api/v1/admin/banners/{$banner->id}", ['starts_at' => '2026-12-01T09:00:00+07:00'])
            ->assertOk()
            ->assertJsonPath('data.status', Banner::STATUS_SCHEDULED);

        $this->assertSame('2026-12-01 02:00:00', $banner->fresh()->starts_at->format('Y-m-d H:i:s'));

        $this->travelTo('2026-12-01 02:00:01');
        $this->getJson('/api/v1/banners')->assertJsonCount(1, 'data');
    }

    public function test_replaced_and_deleted_images_are_removed_from_storage(): void
    {
        Storage::fake('public');
        $this->actingAsRole('admin');

        [$old, $new, $mobile] = [$this->upload(), $this->upload(), $this->upload()];
        $id = $this->postJson('/api/v1/admin/banners', [
            'title'        => 'GPU week',
            'image'        => $old,
            'mobile_image' => $mobile,
        ])->assertCreated()->json('data.id');

        // In use, so the upload endpoint will not delete it
        $this->deleteJson('/api/v1/admin/uploads/image', ['path' => $mobile])->assertUnprocessable();

        $this->putJson("/api/v1/admin/banners/{$id}", ['image' => $new])->assertOk();
        Storage::disk('public')->assertMissing(substr($old, strlen('/storage/')));
        Storage::disk('public')->assertExists(substr($new, strlen('/storage/')));

        $this->deleteJson("/api/v1/admin/banners/{$id}")->assertOk();
        Storage::disk('public')->assertMissing(substr($new, strlen('/storage/')));
        Storage::disk('public')->assertMissing(substr($mobile, strlen('/storage/')));
    }

    public function test_admin_can_reorder_banners(): void
    {
        $this->actingAsRole('admin');
        [$a, $b, $c] = [$this->makeBanner(), $this->makeBanner(), $this->makeBanner()];

        $this->postJson('/api/v1/admin/banners/reorder', ['ids' => [$c->id, $a->id, $b->id]])
            ->assertOk()
            ->assertJsonPath('data.0.id', $c->id)
            ->assertJsonPath('data.1.id', $a->id)
            ->assertJsonPath('data.2.id', $b->id);

        $this->postJson('/api/v1/admin/banners/reorder', ['ids' => [$a->id, 999]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('ids.1');
    }

    public function test_permissions(): void
    {
        $banner = $this->makeBanner();

        $this->getJson('/api/v1/admin/banners')->assertUnauthorized();

        $this->actingAsRole('customer');
        $this->getJson('/api/v1/admin/banners')->assertForbidden();

        $this->actingAsRole('staff');
        $this->getJson('/api/v1/admin/banners')->assertOk();
        $this->patchJson("/api/v1/admin/banners/{$banner->id}", ['title' => 'Edited'])->assertOk();
        $this->deleteJson("/api/v1/admin/banners/{$banner->id}")->assertForbidden();
    }

    public function test_the_nightly_cleanup_keeps_phone_pictures_in_use(): void
    {
        Storage::fake('public');
        foreach (['desktop', 'phone', 'orphan'] as $name) {
            Storage::disk('public')->put("banners/{$name}.jpg", 'x');
        }
        $this->makeBanner(['image' => '/storage/banners/desktop.jpg', 'mobile_image' => '/storage/banners/phone.jpg']);

        $this->artisan('images:cleanup-orphans', ['--hours' => -1])->assertSuccessful();

        Storage::disk('public')->assertExists(['banners/desktop.jpg', 'banners/phone.jpg']);
        Storage::disk('public')->assertMissing('banners/orphan.jpg');
    }
}
