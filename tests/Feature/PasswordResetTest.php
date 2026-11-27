<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\Feature\Concerns\InteractsWithCatalog;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use InteractsWithCatalog, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    private function resetBody(string $token, string $password = 'NewSecret123'): array
    {
        return [
            'token'                 => $token,
            'email'                 => 'dara@example.com',
            'password'              => $password,
            'password_confirmation' => $password,
        ];
    }

    public function test_reset_link_opens_the_react_page(): void
    {
        Notification::fake();
        config(['app.frontend_url' => 'https://shop.test']);
        $user = User::factory()->create(['email' => 'dara@example.com']);

        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'dara@example.com'])
            ->assertOk()
            ->assertJsonPath('success', true);

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
            $url = $notification->toMail($user)->actionUrl;

            return str_starts_with($url, 'https://shop.test/reset-password?token=')
                && str_ends_with($url, '&email=dara%40example.com');
        });
    }

    public function test_unknown_email_gets_the_same_answer(): void
    {
        Notification::fake();

        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.com'])
            ->assertOk()
            ->assertJsonPath('message', 'If an account exists for this email, a reset link has been sent.');

        Notification::assertNothingSent();

        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'not-an-email'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_reset_changes_the_password_and_logs_out_everywhere(): void
    {
        $user = User::factory()->create(['email' => 'dara@example.com', 'is_active' => true]);
        $user->assignRole('customer');
        $user->createToken('phone');
        $token = Password::createToken($user);

        $this->postJson('/api/v1/auth/reset-password', $this->resetBody($token))->assertOk();

        $user->refresh();
        $this->assertTrue(Hash::check('NewSecret123', $user->password));
        $this->assertSame(0, $user->tokens()->count());   // the phone is logged out

        // The link works only once
        $this->postJson('/api/v1/auth/reset-password', $this->resetBody($token, 'Another123'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->postJson('/api/v1/auth/login', ['email' => 'dara@example.com', 'password' => 'NewSecret123'])
            ->assertOk();
    }

    public function test_wrong_token_and_weak_password_are_rejected(): void
    {
        $user = User::factory()->create(['email' => 'dara@example.com']);
        $oldHash = $user->password;

        $this->postJson('/api/v1/auth/reset-password', $this->resetBody('wrong-token'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->postJson('/api/v1/auth/reset-password', [
            'token'                 => Password::createToken($user),
            'email'                 => 'dara@example.com',
            'password'              => 'short',
            'password_confirmation' => 'other',
        ])->assertUnprocessable()->assertJsonValidationErrors('password');

        $this->assertSame($oldHash, $user->fresh()->password);
    }
}
