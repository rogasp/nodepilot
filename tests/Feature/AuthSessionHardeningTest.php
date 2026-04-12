<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Auth\NodepilotAppAuthentication;
use Filament\Auth\Pages\EditProfile;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\TestCase;

class AuthSessionHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    protected function enableAppAuthentication(User $user): void
    {
        $user->saveAppAuthenticationSecret(app(NodepilotAppAuthentication::class)->generateSecret());
        $user->saveAppAuthenticationRecoveryCodes(['test-recovery-code']);
    }

    protected function signInToPanel(User $user): void
    {
        $this->actingAs($user);
        Filament::auth()->login($user);
    }

    public function test_session_configuration_defaults_are_hardened(): void
    {
        $this->assertSame(120, config('session.lifetime'));
        $this->assertFalse(config('session.expire_on_close'));
        $this->assertTrue(config('session.encrypt'));
        $this->assertSame('lax', config('session.same_site'));
    }

    public function test_login_attempts_are_rate_limited_after_repeated_failures(): void
    {
        User::factory()->admin()->create([
            'email' => 'rate-limit@example.com',
            'password' => 'correct-password',
        ]);

        $rateLimiterKey = 'livewire-rate-limiter:'.sha1(Login::class.'|authenticate|'.request()->ip());
        RateLimiter::clear($rateLimiterKey);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            Livewire::test(Login::class)
                ->fillForm([
                    'email' => 'rate-limit@example.com',
                    'password' => 'wrong-password',
                    'remember' => true,
                ])
                ->call('authenticate')
                ->assertHasErrors(['data.email']);
        }

        $this->assertTrue(RateLimiter::tooManyAttempts($rateLimiterKey, 5));
    }

    public function test_sensitive_profile_changes_require_the_current_password(): void
    {
        $user = User::factory()->admin()->create([
            'email' => 'profile-owner@example.com',
        ]);

        $this->enableAppAuthentication($user);
        $this->signInToPanel($user);

        Livewire::test(EditProfile::class)
            ->fillForm([
                'email' => 'changed@example.com',
            ])
            ->call('save')
            ->assertHasFormErrors(['currentPassword']);
    }
}
