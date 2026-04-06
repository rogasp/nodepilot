<?php

namespace Tests\Feature;

use App\Filament\Resources\Servers\Pages\CreateServer;
use App\Filament\Resources\Servers\Pages\EditServer;
use App\Filament\Resources\Servers\Pages\ListServers;
use App\Filament\Resources\Servers\Pages\ViewServer;
use App\Models\Server;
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

        $this->signInToPanel($admin);

        Livewire::test(CreateServer::class)
            ->fillForm([
                'name' => 'Docker Gateway',
                'description' => 'Main Docker entry host',
                'host' => 'docker-gateway.example.internal',
                'port' => 2222,
                'connection_type' => 'ssh',
                'ssh_user' => 'nodepilot',
                'auth_method' => 'ssh_key',
                'ssh_key_name' => 'nodepilot-prod',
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
            'has_docker' => false,
        ]);
    }

    public function test_admin_can_update_a_server_from_the_resource(): void
    {
        $admin = User::factory()->admin()->create();
        $server = Server::create([
            'name' => 'Initial Host',
            'slug' => 'initial-host',
            'host' => 'initial.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'environment' => 'test',
            'has_docker' => true,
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
                'auth_method' => 'ssh_key',
                'ssh_key_name' => 'nodepilot-test',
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
    }
}
