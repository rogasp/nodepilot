<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Auth\NodepilotAppAuthentication;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Facades\Filament;
use Filament\Pages\Dashboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MultiFactorAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    protected function signInToPanel(User $user): void
    {
        $this->actingAs($user);
        Filament::auth()->login($user);
    }

    public function test_user_model_supports_filament_app_authentication(): void
    {
        $user = User::factory()->create();

        $this->assertInstanceOf(HasAppAuthentication::class, $user);
        $this->assertInstanceOf(HasAppAuthenticationRecovery::class, $user);
        $this->assertNull($user->getAppAuthenticationSecret());
        $this->assertNull($user->getAppAuthenticationRecoveryCodes());

        $user->saveAppAuthenticationSecret('test-secret');
        $user->saveAppAuthenticationRecoveryCodes(['test-recovery-code']);

        $user = $user->fresh();

        $this->assertSame('test-secret', $user->getAppAuthenticationSecret());
        $this->assertSame(['test-recovery-code'], $user->getAppAuthenticationRecoveryCodes());
    }

    public function test_admin_panel_requires_recoverable_app_authentication(): void
    {
        $panel = Filament::getPanel('admin');
        $providers = $panel->getMultiFactorAuthenticationProviders();
        $provider = $providers['app'];

        $this->assertTrue($panel->hasProfile());
        $this->assertTrue($panel->isMultiFactorAuthenticationRequired());
        $this->assertArrayHasKey('app', $providers);
        $this->assertInstanceOf(AppAuthentication::class, $provider);

        /** @var AppAuthentication $provider */
        $this->assertTrue($provider->isRecoverable());
    }

    public function test_setup_code_verification_does_not_consume_the_current_totp_code(): void
    {
        $provider = app(NodepilotAppAuthentication::class);
        $secret = $provider->generateSecret();
        $code = $provider->getCurrentCode(new class($secret) implements HasAppAuthentication, HasAppAuthenticationRecovery
        {
            public function __construct(private readonly string $secret) {}

            public function getAppAuthenticationSecret(): ?string
            {
                return $this->secret;
            }

            public function saveAppAuthenticationSecret(?string $secret): void {}

            public function getAppAuthenticationHolderName(): string
            {
                return 'test@example.com';
            }

            public function getAppAuthenticationRecoveryCodes(): ?array
            {
                return null;
            }

            public function saveAppAuthenticationRecoveryCodes(?array $codes): void {}
        });

        $this->assertTrue($provider->verifySetupCode($code, $secret));
        $this->assertTrue($provider->verifyCode($code, $secret));
    }

    public function test_user_without_mfa_is_redirected_to_required_setup_page(): void
    {
        $user = User::factory()->admin()->create();

        $this->signInToPanel($user);

        $this->get(Dashboard::getUrl(panel: 'admin'))
            ->assertRedirect(Filament::getPanel('admin')->getSetUpRequiredMultiFactorAuthenticationUrl());
    }

    public function test_user_with_mfa_can_access_the_dashboard(): void
    {
        $user = User::factory()->admin()->create();

        $user->saveAppAuthenticationSecret(AppAuthentication::make()->generateSecret());
        $user->saveAppAuthenticationRecoveryCodes(['backup-code']);

        $this->signInToPanel($user);

        $this->get(Dashboard::getUrl(panel: 'admin'))
            ->assertOk();
    }
}
