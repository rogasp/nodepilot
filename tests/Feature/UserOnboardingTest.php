<?php

namespace Tests\Feature;

use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\User;
use Filament\Facades\Filament;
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
}
