<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\VerifyEmailAddress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\InteractsWithCatalog;
use Tests\TestCase;

/** Settings > General Profile, Security & Password, and "confirm your email". */
class ProfileTest extends TestCase
{
    use RefreshDatabase, InteractsWithCatalog;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        config(['app.frontend_url' => 'https://gammax.example']);
    }

    private function customer(array $attributes = []): User
    {
        $user = User::factory()->create(array_merge(['password' => Hash::make('OldPass123')], $attributes));
        $user->assignRole('customer');
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_the_name_and_phone_are_saved_on_the_server(): void
    {
        $user = $this->customer(['phone' => null]);

        $this->putJson('/api/v1/profile', ['name' => 'Sok Dara', 'email' => $user->email, 'phone' => '012345678'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Sok Dara')
            ->assertJsonPath('data.phone', '012345678')
            ->assertJsonPath('data.email_verified', true);

        $this->assertSame('Sok Dara', $user->fresh()->name);
    }

    public function test_a_new_email_needs_the_password_and_must_be_confirmed_again(): void
    {
        Notification::fake();
        $user = $this->customer();

        $this->putJson('/api/v1/profile', ['name' => $user->name, 'email' => 'new@example.com'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');

        $this->putJson('/api/v1/profile', ['name' => $user->name, 'email' => 'new@example.com', 'current_password' => 'OldPass123'])
            ->assertOk()
            ->assertJsonPath('data.email', 'new@example.com')
            ->assertJsonPath('data.email_verified', false);

        Notification::assertSentTo($user->fresh(), VerifyEmailAddress::class);
    }

    public function test_an_email_or_phone_of_another_account_is_refused(): void
    {
        User::factory()->create(['email' => 'taken@example.com', 'phone' => '099999999']);
        $user = $this->customer();

        $this->putJson('/api/v1/profile', ['name' => 'X', 'email' => 'taken@example.com', 'current_password' => 'OldPass123'])
            ->assertStatus(422)->assertJsonValidationErrors('email');
        $this->putJson('/api/v1/profile', ['name' => 'X', 'email' => $user->email, 'phone' => '099999999'])
            ->assertStatus(422)->assertJsonValidationErrors('phone');
    }

    public function test_the_password_changes_only_with_the_current_one(): void
    {
        $user = $this->customer();

        $this->putJson('/api/v1/profile/password', [
            'current_password' => 'Wrong1234', 'password' => 'NewPass456', 'password_confirmation' => 'NewPass456',
        ])->assertStatus(422)->assertJsonValidationErrors('current_password');

        $this->putJson('/api/v1/profile/password', [
            'current_password' => 'OldPass123', 'password' => 'NewPass456', 'password_confirmation' => 'NewPass456',
        ])->assertOk();

        $this->assertTrue(Hash::check('NewPass456', $user->fresh()->password));
    }

    public function test_sign_up_sends_a_confirm_link_to_the_react_page_and_the_link_confirms(): void
    {
        Notification::fake();

        $this->postJson('/api/v1/auth/register', [
            'name' => 'Dara', 'email' => 'dara@example.com', 'password' => 'Secret123', 'password_confirmation' => 'Secret123',
        ])->assertSuccessful();

        $user = User::where('email', 'dara@example.com')->firstOrFail();
        $this->assertFalse($user->hasVerifiedEmail());

        $link = null;
        Notification::assertSentTo($user, VerifyEmailAddress::class, function ($n) use ($user, &$link) {
            $link = $n->toMail($user)->actionUrl;

            return true;
        });
        $this->assertStringStartsWith("https://gammax.example/verify-email/{$user->id}/", $link);

        // The React page sends the same path parts and query to the API
        $api = '/api/v1/auth'.substr(parse_url($link, PHP_URL_PATH), 0).'?'.parse_url($link, PHP_URL_QUERY);
        $this->getJson($api)->assertOk();
        $this->assertTrue($user->fresh()->hasVerifiedEmail());

        // A changed link is refused
        $this->getJson(str_replace('signature=', 'signature=x', $api))->assertForbidden();
    }

    public function test_resend_sends_a_new_link_until_confirmed(): void
    {
        Notification::fake();
        $user = $this->customer(['email_verified_at' => null]);

        $this->postJson('/api/v1/auth/email/resend')->assertOk();
        Notification::assertSentTo($user, VerifyEmailAddress::class);
    }
}
