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
                'private_key' => "-----BEGIN OPENSSH PRIVATE KEY-----\nprod-key\n-----END OPENSSH PRIVATE KEY-----",
                'generated_by_system' => true,
            ]);

        $this->app->instance(SshKeyProvisioner::class, $provisioner);

        $this->signInToPanel($admin);

        Livewire::test(CreateSshKey::class)
            ->fillForm([
                'name' => 'Production key',
                'algorithm' => 'ed25519',
                'storage_driver' => 'external_secret',
                'private_key_reference' => 'vault://nodepilot/production-key',
                'is_active' => true,
                'notes' => 'Primary production SSH key',
            ])
            ->assertSchemaStateSet([
                'slug' => 'production-key',
            ])
            ->call('create')
            ->assertSet('generatedKeyReveal.private_key', "-----BEGIN OPENSSH PRIVATE KEY-----\nprod-key\n-----END OPENSSH PRIVATE KEY-----")
            ->assertHasNoFormErrors()
            ->call('create')
            ->assertRedirect();

        $this->assertDatabaseHas('ssh_keys', [
            'name' => 'Production key',
            'slug' => 'production-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:prod-key',
            'private_key_reference' => 'vault://nodepilot/production-key',
            'storage_driver' => 'external_secret',
            'generated_by_system' => true,
        ]);
    }

    public function test_admin_can_register_an_existing_private_key_reference(): void
    {
        $admin = User::factory()->admin()->create();

        $this->signInToPanel($admin);

        Livewire::test(CreateSshKey::class)
            ->fillForm([
                'provisioning_mode' => 'reference_existing',
                'name' => 'Imported key',
                'algorithm' => 'rsa',
                'fingerprint' => 'SHA256:imported-key',
                'storage_driver' => 'external_secret',
                'private_key_reference' => 'vault://nodepilot/imported-key',
                'is_active' => true,
                'public_key' => 'ssh-rsa AAAAB3NzaImported imported@example',
                'notes' => 'Imported from existing vault storage',
            ])
            ->assertSchemaStateSet([
                'slug' => 'imported-key',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('ssh_keys', [
            'name' => 'Imported key',
            'slug' => 'imported-key',
            'storage_driver' => 'external_secret',
            'private_key_reference' => 'vault://nodepilot/imported-key',
            'generated_by_system' => false,
        ]);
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
                'algorithm' => 'ed25519',
                'fingerprint' => 'SHA256:updated-key',
                'storage_driver' => 'external_secret',
                'private_key_reference' => 'vault://nodepilot/prod-key',
                'generated_by_system' => true,
                'is_active' => false,
                'public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIUpdated updated@example',
                'notes' => 'Rotated key',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $sshKey->refresh();

        $this->assertSame('Updated key', $sshKey->name);
        $this->assertSame('updated-key', $sshKey->slug);
        $this->assertSame('ed25519', $sshKey->algorithm);
        $this->assertSame('SHA256:updated-key', $sshKey->fingerprint);
        $this->assertSame('vault://nodepilot/prod-key', $sshKey->private_key_reference);
        $this->assertSame('external_secret', $sshKey->storage_driver);
        $this->assertTrue($sshKey->generated_by_system);
        $this->assertFalse($sshKey->is_active);
    }
}
