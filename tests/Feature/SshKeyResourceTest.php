<?php

namespace Tests\Feature;

use App\Domain\Ssh\SshKeyProvisioner;
use App\Filament\Resources\SshKeys\Pages\CreateSshKey;
use App\Filament\Resources\SshKeys\Pages\EditSshKey;
use App\Filament\Resources\SshKeys\Pages\ListSshKeys;
use App\Models\SshKey;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SshKeyResourceTest extends TestCase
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

    public function test_viewer_cannot_access_the_ssh_key_inventory_pages(): void
    {
        $viewer = User::factory()->viewer()->create();

        $this->signInToPanel($viewer);

        Livewire::test(ListSshKeys::class)
            ->assertStatus(403);

        Livewire::test(CreateSshKey::class)
            ->assertStatus(403);
    }

    public function test_admin_can_create_an_ssh_key_record(): void
    {
        $admin = User::factory()->admin()->create();

        $provisioner = \Mockery::mock(SshKeyProvisioner::class);
        $provisioner->shouldReceive('generate')
            ->once()
            ->with('production-key', 'ed25519')
            ->andReturn([
                'fingerprint' => 'SHA256:prod-key',
                'public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIProdKey prod@example',
                'private_key_reference' => '/srv/nodepilot/managed-ssh-keys/production-key',
                'storage_driver' => 'system_path',
                'generated_by_system' => true,
            ]);

        $this->app->instance(SshKeyProvisioner::class, $provisioner);

        $this->signInToPanel($admin);

        Livewire::test(CreateSshKey::class)
            ->fillForm([
                'name' => 'Production key',
                'algorithm' => 'ed25519',
                'is_active' => true,
                'notes' => 'Primary production SSH key',
            ])
            ->assertSchemaStateSet([
                'slug' => 'production-key',
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertRedirect();

        $this->assertDatabaseHas('ssh_keys', [
            'name' => 'Production key',
            'slug' => 'production-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:prod-key',
            'public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIProdKey prod@example',
            'private_key_reference' => '/srv/nodepilot/managed-ssh-keys/production-key',
            'storage_driver' => 'system_path',
            'generated_by_system' => true,
        ]);
    }

    public function test_admin_can_view_the_generated_public_key(): void
    {
        $admin = User::factory()->admin()->create();
        $sshKey = SshKey::create([
            'name' => 'Generated key',
            'slug' => 'generated-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:generated-key',
            'public_key' => 'ssh-ed25519 AAAAC3NzaGenerated generated@example',
            'private_key_reference' => '/srv/nodepilot/managed-ssh-keys/generated-key',
            'storage_driver' => 'system_path',
            'generated_by_system' => true,
            'is_active' => true,
        ]);

        $this->signInToPanel($admin);

        Livewire::test(\App\Filament\Resources\SshKeys\Pages\ViewSshKey::class, ['record' => $sshKey->getKey()])
            ->assertSee('ssh-ed25519 AAAAC3NzaGenerated generated@example')
            ->assertSee('SHA256:generated-key');
    }

    public function test_admin_can_update_an_ssh_key_record(): void
    {
        $admin = User::factory()->admin()->create();
        $sshKey = SshKey::create([
            'name' => 'Old key',
            'slug' => 'old-key',
            'algorithm' => 'rsa',
            'fingerprint' => 'SHA256:old-key',
            'public_key' => 'ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAABAQCold old@example',
            'private_key_reference' => '/secure/keys/old',
            'storage_driver' => 'system_path',
            'generated_by_system' => false,
            'is_active' => true,
        ]);

        $this->signInToPanel($admin);

        Livewire::test(EditSshKey::class, ['record' => $sshKey->getKey()])
            ->fillForm([
                'name' => 'Updated key',
                'slug' => 'updated-key',
                'is_active' => false,
                'notes' => 'Rotated key',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $sshKey->refresh();

        $this->assertSame('Updated key', $sshKey->name);
        $this->assertSame('updated-key', $sshKey->slug);
        $this->assertSame('rsa', $sshKey->algorithm);
        $this->assertSame('SHA256:old-key', $sshKey->fingerprint);
        $this->assertSame('/secure/keys/old', $sshKey->private_key_reference);
        $this->assertSame('system_path', $sshKey->storage_driver);
        $this->assertFalse($sshKey->generated_by_system);
        $this->assertFalse($sshKey->is_active);
    }
}
