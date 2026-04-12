<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Auth\NodepilotAppAuthentication;
use Filament\Auth\Notifications\ResetPassword as ResetPasswordNotification;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset;
use Filament\Auth\Pages\PasswordReset\ResetPassword;
use Filament\Facades\Filament;
use Filament\Pages\Dashboard;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Livewire\Livewire;
use Tests\TestCase;

class PasswordResetTest extends TestCase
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

    public function test_password_reset_request_page_is_available_to_signed_out_users(): void
    {
        $this->get(Filament::getPanel('admin')->getRequestPasswordResetUrl())
            ->assertOk();
    }

    public function test_password_reset_request_sends_a_panel_reset_link(): void
    {
        Notification::fake();

        $user = User::factory()->admin()->create([
            'email' => 'reset-user@example.com',
        ]);

        Livewire::test(RequestPasswordReset::class)
            ->fillForm([
                'email' => $user->email,
            ])
            ->call('request')
            ->assertHasNoFormErrors();

        Notification::assertSentTo(
            [$user],
            ResetPasswordNotification::class,
            function (ResetPasswordNotification $notification) use ($user): bool {
                return str_contains($notification->url, '/admin/password-reset/reset')
                    && str_contains($notification->url, 'email='.urlencode($user->email));
            },
        );
    }

    public function test_user_can_complete_the_password_reset_flow(): void
    {
        $user = User::factory()->admin()->create([
            'password' => 'old-secure-password',
        ]);

        /** @var PasswordBroker $passwordBroker */
        $passwordBroker = Password::broker();
        $token = $passwordBroker->createToken($user);

        Livewire::test(ResetPassword::class, [
            'email' => $user->email,
            'token' => $token,
        ])
            ->fillForm([
                'password' => 'new-secure-password',
                'passwordConfirmation' => 'new-secure-password',
            ])
            ->call('resetPassword')
            ->assertHasNoFormErrors()
            ->assertRedirect(Filament::getPanel('admin')->getLoginUrl());

        $user->refresh();

        $this->assertTrue(Hash::check('new-secure-password', $user->password));
    }

    public function test_existing_authenticated_session_is_rejected_after_password_change(): void
    {
        $user = User::factory()->admin()->create([
            'password' => 'old-secure-password',
        ]);

        $this->enableAppAuthentication($user);
        $this->signInToPanel($user);

        $this->get(Dashboard::getUrl(panel: 'admin'))
            ->assertOk();

        $user->forceFill([
            'password' => 'new-secure-password',
        ])->save();

        $this->get(Dashboard::getUrl(panel: 'admin'))
            ->assertRedirect(Filament::getPanel('admin')->getLoginUrl());
    }
}
