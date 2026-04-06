<?php

namespace Tests\Feature;

use App\Domain\Ssh\SshKeyProvisioner;
use App\Filament\Resources\Servers\Pages\CreateServer;
use App\Filament\Resources\Servers\Pages\EditServer;
use App\Filament\Resources\Servers\Pages\ListServers;
use App\Filament\Resources\Servers\Pages\ViewServer;
use App\Models\Server;
use App\Models\SshKey;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ServerResourceTest extends TestCase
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

    public function test_viewer_can_access_list_and_view_pages_but_not_create_or_edit_pages(): void
    {
        $viewer = User::factory()->viewer()->create();
        $server = Server::create([
            'name' => 'Viewer Host',
            'slug' => 'viewer-host',
            'host' => 'viewer.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'environment' => 'lab',
            'has_docker' => false,
            'is_active' => true,
        ]);

        $this->signInToPanel($viewer);

        Livewire::test(ListServers::class)
            ->assertStatus(200);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertStatus(200);

        Livewire::test(CreateServer::class)
            ->assertStatus(403);

        Livewire::test(EditServer::class, ['record' => $server->getKey()])
            ->assertStatus(403);
    }

    public function test_list_page_shows_server_records_to_authorized_users(): void
    {
        $viewer = User::factory()->viewer()->create();
        $servers = collect([
            Server::create([
                'name' => 'Mail Host',
                'slug' => 'mail-host',
                'host' => 'mail.example.internal',
                'port' => 22,
                'connection_type' => 'ssh',
                'ssh_user' => 'nodepilot',
                'auth_method' => 'ssh_key',
                'environment' => 'prod',
                'has_docker' => true,
                'is_active' => true,
            ]),
            Server::create([
                'name' => 'VPN Host',
                'slug' => 'vpn-host',
                'host' => 'vpn.example.internal',
                'port' => 2222,
                'connection_type' => 'ssh',
                'ssh_user' => 'nodepilot',
                'auth_method' => 'ssh_key',
                'environment' => 'home',
                'has_docker' => false,
                'is_active' => true,
            ]),
        ]);

        $this->signInToPanel($viewer);

        Livewire::test(ListServers::class)
            ->assertCanSeeTableRecords($servers);
    }

    public function test_admin_can_create_a_server_from_the_resource(): void
    {
        $admin = User::factory()->admin()->create();
        $sshKey = SshKey::create([
            'name' => 'Production key',
            'slug' => 'production-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:prod-key',
            'public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIProdKey prod@example',
            'private_key_reference' => '/secure/keys/prod',
            'storage_driver' => 'system_path',
            'generated_by_system' => false,
            'is_active' => true,
        ]);

        $this->signInToPanel($admin);

        Livewire::test(CreateServer::class)
            ->fillForm([
                'name' => 'Docker Gateway',
                'description' => 'Main Docker entry host',
                'host' => 'docker-gateway.example.internal',
                'port' => 2222,
                'connection_type' => 'ssh',
                'ssh_user' => 'nodepilot',
                'ssh_key_id' => $sshKey->id,
                'environment' => 'prod',
                'is_active' => true,
                'tags' => ['docker', 'gateway'],
            ])
            ->assertSchemaStateSet([
                'slug' => 'docker-gateway',
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertRedirect();

        $this->assertDatabaseHas('servers', [
            'name' => 'Docker Gateway',
            'slug' => 'docker-gateway',
            'host' => 'docker-gateway.example.internal',
            'environment' => 'prod',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'ssh_key_id' => $sshKey->id,
            'has_docker' => false,
        ]);
    }

    public function test_admin_can_generate_an_ssh_key_inline_from_the_server_form(): void
    {
        $admin = User::factory()->admin()->create();

        $provisioner = \Mockery::mock(SshKeyProvisioner::class);
        $provisioner->shouldReceive('generate')
            ->once()
            ->with('inline-key', 'ed25519')
            ->andReturn([
                'fingerprint' => 'SHA256:inline-key',
                'public_key' => 'ssh-ed25519 AAAAC3NzaInline inline@example',
                'private_key' => "-----BEGIN OPENSSH PRIVATE KEY-----\ninline-key\n-----END OPENSSH PRIVATE KEY-----",
                'generated_by_system' => true,
            ]);

        $this->app->instance(SshKeyProvisioner::class, $provisioner);

        $this->signInToPanel($admin);

        Livewire::test(CreateServer::class)
            ->mountFormComponentAction('ssh_key_id', 'createSshKey')
            ->setFormComponentActionData([
                'provisioning_mode' => 'generate',
                'name' => 'Inline key',
                'algorithm' => 'ed25519',
                'storage_driver' => 'external_secret',
                'private_key_reference' => 'vault://nodepilot/inline-key',
                'is_active' => true,
            ])
            ->assertSchemaStateSet([
                'slug' => 'inline-key',
            ])
            ->callMountedFormComponentAction()
            ->assertSet('inlineGeneratedSshKeyReveal.private_key', "-----BEGIN OPENSSH PRIVATE KEY-----\ninline-key\n-----END OPENSSH PRIVATE KEY-----")
            ->assertSet('data.ssh_key_id', SshKey::query()->value('id'))
            ->callMountedFormComponentAction();

        $sshKey = SshKey::query()->firstOrFail();

        $this->assertSame('Inline key', $sshKey->name);
        $this->assertSame('SHA256:inline-key', $sshKey->fingerprint);
        $this->assertSame('vault://nodepilot/inline-key', $sshKey->private_key_reference);
        $this->assertTrue($sshKey->generated_by_system);
    }

    public function test_admin_can_update_a_server_from_the_resource(): void
    {
        $admin = User::factory()->admin()->create();
        $sshKey = SshKey::create([
            'name' => 'Lab key',
            'slug' => 'lab-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:lab-key',
            'public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAILabKey lab@example',
            'private_key_reference' => '/secure/keys/lab',
            'storage_driver' => 'system_path',
            'generated_by_system' => false,
            'is_active' => true,
        ]);

        $server = Server::create([
            'name' => 'Initial Host',
            'slug' => 'initial-host',
            'host' => 'initial.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'ssh_key_id' => $sshKey->id,
            'environment' => 'test',
            'has_docker' => true,
            'is_active' => true,
        ]);

        $updatedSshKey = SshKey::create([
            'name' => 'Updated key',
            'slug' => 'updated-key',
            'algorithm' => 'rsa',
            'fingerprint' => 'SHA256:updated-key',
            'public_key' => 'ssh-rsa AAAAB3NzaUpdated updated@example',
            'private_key_reference' => '/secure/keys/updated',
            'storage_driver' => 'external_secret',
            'generated_by_system' => true,
            'is_active' => true,
        ]);

        $this->signInToPanel($admin);

        Livewire::test(EditServer::class, ['record' => $server->getKey()])
            ->fillForm([
                'name' => 'Updated Host',
                'slug' => 'updated-host',
                'description' => 'Updated description',
                'host' => 'updated.example.internal',
                'port' => 2200,
                'connection_type' => 'ssh',
                'ssh_user' => 'ops',
                'ssh_key_id' => $updatedSshKey->id,
                'environment' => 'lab',
                'is_active' => false,
                'tags' => ['ops', 'lab'],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $server->refresh();

        $this->assertSame('Updated Host', $server->name);
        $this->assertSame('updated-host', $server->slug);
        $this->assertSame('updated.example.internal', $server->host);
        $this->assertSame(2200, $server->port);
        $this->assertSame('ops', $server->ssh_user);
        $this->assertSame('lab', $server->environment);
        $this->assertTrue($server->has_docker);
        $this->assertFalse($server->is_active);
        $this->assertSame(['ops', 'lab'], $server->tags);
        $this->assertSame($updatedSshKey->id, $server->ssh_key_id);
    }
}

