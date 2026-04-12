<?php

namespace Tests\Feature;

use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\User;
use App\Support\Auth\NodepilotAppAuthentication;
use Filament\Facades\Filament;
use Filament\Pages\Dashboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class UserOnboardingTest extends TestCase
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

    protected function enableAppAuthentication(User $user): void
    {
        $user->saveAppAuthenticationSecret(app(NodepilotAppAuthentication::class)->generateSecret());
        $user->saveAppAuthenticationRecoveryCodes(['test-recovery-code']);
    }

    public function test_initial_admin_can_be_created_when_no_users_exist(): void
    {
        $this->artisan('nodepilot:create-initial-admin')
            ->expectsQuestion('Admin name', 'Primary Admin')
            ->expectsQuestion('Admin email', 'admin@example.com')
            ->expectsQuestion('Admin password (minimum 12 characters)', 'super-secure-password')
            ->expectsQuestion('Confirm admin password', 'super-secure-password')
            ->expectsOutput('Created initial admin [Primary Admin] with email [admin@example.com].')
            ->assertSuccessful();

        $this->assertDatabaseHas('users', [
            'name' => 'Primary Admin',
            'email' => 'admin@example.com',
            'role' => User::ROLE_ADMIN,
        ]);
    }

    public function test_initial_admin_command_fails_when_users_already_exist(): void
    {
        User::factory()->admin()->create();

        $this->artisan('nodepilot:create-initial-admin')
            ->expectsOutput('An initial admin can only be created when no users exist yet.')
            ->assertFailed();
    }

    public function test_viewer_cannot_access_user_onboarding_pages(): void
    {
        $viewer = User::factory()->viewer()->create();

        $this->signInToPanel($viewer);

        Livewire::test(ListUsers::class)
            ->assertStatus(403);

        Livewire::test(CreateUser::class)
            ->assertStatus(403);
    }

    public function test_admin_can_create_additional_users_through_the_panel(): void
    {
        $admin = User::factory()->admin()->create();

        $this->signInToPanel($admin);

        Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'Ops Teammate',
                'email' => 'ops@example.com',
                'role' => User::ROLE_ADMIN,
                'password' => 'another-secure-password',
                'passwordConfirmation' => 'another-secure-password',
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertRedirect();

        $this->assertDatabaseHas('users', [
            'name' => 'Ops Teammate',
            'email' => 'ops@example.com',
            'role' => User::ROLE_ADMIN,
        ]);
    }

    public function test_admin_can_deactivate_and_reactivate_a_user_through_the_panel(): void
    {
        $admin = User::factory()->admin()->create();
        $viewer = User::factory()->viewer()->create();

        $this->signInToPanel($admin);

        Livewire::test(EditUser::class, ['record' => $viewer->getKey()])
            ->fillForm([
                'name' => $viewer->name,
                'email' => $viewer->email,
                'role' => $viewer->role,
                'is_active' => false,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $viewer->refresh();

        $this->assertFalse($viewer->isActive());

        Livewire::test(EditUser::class, ['record' => $viewer->getKey()])
            ->fillForm([
                'name' => $viewer->name,
                'email' => $viewer->email,
                'role' => $viewer->role,
                'is_active' => true,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($viewer->fresh()->isActive());
    }

    public function test_inactive_user_cannot_access_the_admin_panel(): void
    {
        $user = User::factory()->admin()->inactive()->create();

        $this->enableAppAuthentication($user);
        $this->signInToPanel($user);

        $this->get(Dashboard::getUrl(panel: 'admin'))
            ->assertForbidden();
    }

    public function test_admin_can_reset_mfa_for_a_locked_out_user(): void
    {
        $admin = User::factory()->admin()->create();
        $viewer = User::factory()->viewer()->create();

        $this->enableAppAuthentication($viewer);
        $this->signInToPanel($admin);

        Livewire::test(EditUser::class, ['record' => $viewer->getKey()])
            ->assertActionExists('resetMultiFactorAuthentication')
            ->callAction('resetMultiFactorAuthentication');

        $viewer->refresh();

        $this->assertNull($viewer->getAppAuthenticationSecret());
        $this->assertNull($viewer->getAppAuthenticationRecoveryCodes());
    }

    public function test_admin_cannot_deactivate_their_own_account_from_the_panel(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->admin()->create();

        $this->signInToPanel($admin);

        Livewire::test(EditUser::class, ['record' => $admin->getKey()])
            ->fillForm([
                'name' => $admin->name,
                'email' => $admin->email,
                'role' => $admin->role,
                'is_active' => false,
            ])
            ->call('save')
            ->assertHasFormErrors(['is_active']);
    }

    public function test_the_last_active_admin_cannot_be_demoted_or_deactivated(): void
    {
        $admin = User::factory()->admin()->create();
        $viewer = User::factory()->viewer()->create();

        $this->signInToPanel($admin);

        Livewire::test(EditUser::class, ['record' => $admin->getKey()])
            ->fillForm([
                'name' => $admin->name,
                'email' => $admin->email,
                'role' => User::ROLE_VIEWER,
                'is_active' => true,
            ])
            ->call('save')
            ->assertHasFormErrors(['role']);

        Livewire::test(EditUser::class, ['record' => $viewer->getKey()])
            ->fillForm([
                'name' => $viewer->name,
                'email' => $viewer->email,
                'role' => $viewer->role,
                'is_active' => false,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($admin->fresh()->isAdmin());
        $this->assertTrue($admin->fresh()->isActive());
    }
}
