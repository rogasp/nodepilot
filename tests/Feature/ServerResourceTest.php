<?php

namespace Tests\Feature;

use App\Domain\Provisioning\AdoptableServerData;
use App\Domain\Provisioning\Exceptions\ProvisioningException;
use App\Domain\Provisioning\HetznerCloudCatalogService;
use App\Domain\Provisioning\HetznerCloudProjectService;
use App\Domain\Provisioning\ProviderProjectManager;
use App\Domain\Provisioning\ProvisioningManager;
use App\Domain\Provisioning\RefreshProviderMetadataService;
use App\Domain\Provisioning\ServerAdoptionManager;
use App\Domain\Ssh\ExecuteDockerContainerActionService;
use App\Domain\Ssh\InstallRuntimeTelemetryAgentService;
use App\Domain\Ssh\ManagedKnownHostsService;
use App\Domain\Ssh\ReadOnlyDockerContainerLogsService;
use App\Domain\Ssh\ReadOnlyDockerContainerSnapshotCommand;
use App\Domain\Ssh\ReadOnlyServerStatusCommand;
use App\Domain\Ssh\RefreshDockerContainerSnapshotsService;
use App\Domain\Ssh\RefreshJobLifecycleManager;
use App\Domain\Ssh\SshCommand;
use App\Domain\Ssh\SshCommandRunner;
use App\Domain\Ssh\SshExecutionResult;
use App\Domain\Ssh\SshKeyProvisioner;
use App\Domain\Ssh\UninstallRuntimeTelemetryAgentException;
use App\Domain\Ssh\UninstallRuntimeTelemetryAgentService;
use App\Filament\Resources\Servers\Pages\AdoptHetznerServer;
use App\Filament\Resources\Servers\Pages\AdoptUpcloudServer;
use App\Filament\Resources\Servers\Pages\CreateServer;
use App\Filament\Resources\Servers\Pages\EditServer;
use App\Filament\Resources\Servers\Pages\ListServers;
use App\Filament\Resources\Servers\Pages\ProvisionHetznerServer;
use App\Filament\Resources\Servers\Pages\ViewContainerLogs;
use App\Filament\Resources\Servers\Pages\ViewServer;
use App\Filament\Resources\Servers\ServerResource;
use App\Jobs\InstallRuntimeTelemetryAgentJob;
use App\Models\ContainerSnapshot;
use App\Models\DiscoveredProviderServer;
use App\Models\DockerProject;
use App\Models\ProviderCredential;
use App\Models\Server;
use App\Models\ServerAction;
use App\Models\ServerStatus;
use App\Models\SshKey;
use App\Models\User;
use App\Support\Auth\NodepilotAppAuthentication;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class ServerResourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        URL::forceRootUrl(null);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        URL::forceRootUrl(null);

        parent::tearDown();
    }

    protected function signInToPanel(User $user): void
    {
        if (blank($user->getAppAuthenticationSecret())) {
            $user->saveAppAuthenticationSecret(app(NodepilotAppAuthentication::class)->generateSecret());
            $user->saveAppAuthenticationRecoveryCodes(['test-recovery-code']);
        }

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
            ->assertStatus(200)
            ->assertActionHidden('runTestConnection')
            ->assertActionHidden('viewContainerLogs')
            ->assertDontSee('Actions');

        Livewire::test(CreateServer::class)
            ->assertStatus(403);

        Livewire::test(EditServer::class, ['record' => $server->getKey()])
            ->assertStatus(403);
    }

    public function test_admin_can_edit_non_deleted_server_but_not_deleted_server(): void
    {
        $admin = User::factory()->admin()->create();

        $activeServer = Server::create([
            'name' => 'Editable Host',
            'slug' => 'editable-host',
            'host' => 'editable.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'provisioning_source' => 'manual',
            'provisioning_state' => 'managed',
            'has_docker' => false,
            'is_active' => true,
        ]);

        $deletedServer = Server::create([
            'name' => 'Deleted Host',
            'slug' => 'deleted-host',
            'host' => 'deleted.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'provisioning_source' => 'hetzner_cloud',
            'provider_server_id' => 'deleted-123',
            'provisioning_state' => 'deleted',
            'has_docker' => false,
            'is_active' => false,
        ]);

        $this->signInToPanel($admin);

        Livewire::test(ViewServer::class, ['record' => $activeServer->getKey()])
            ->assertActionExists('edit');

        Livewire::test(ViewServer::class, ['record' => $deletedServer->getKey()])
            ->assertActionHidden('edit');

        Livewire::test(EditServer::class, ['record' => $activeServer->getKey()])
            ->assertStatus(200);

        Livewire::test(EditServer::class, ['record' => $deletedServer->getKey()])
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

    public function test_list_page_replaces_ssh_columns_with_provider_and_location_context(): void
    {
        $viewer = User::factory()->viewer()->create();

        Server::create([
            'name' => 'Hetzner Host',
            'slug' => 'hetzner-host',
            'host' => 'hetzner.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'provisioning_source' => 'hetzner_cloud',
            'provider_server_id' => '123456',
            'provider_metadata_json' => [
                'datacenter' => [
                    'location' => [
                        'name' => 'fsn1',
                    ],
                ],
            ],
            'has_docker' => true,
            'is_active' => true,
        ]);

        Server::create([
            'name' => 'UpCloud Host',
            'slug' => 'upcloud-host',
            'host' => 'upcloud.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'provisioning_source' => 'upcloud',
            'provider_server_id' => '00c78863-db86-44ea-af70-d6edc4d162bf',
            'provider_metadata_json' => [
                'zone' => 'SE-STO1',
            ],
            'has_docker' => true,
            'is_active' => true,
        ]);

        $this->signInToPanel($viewer);

        Livewire::test(ListServers::class)
            ->assertSee('Provider')
            ->assertSee('Location')
            ->assertSee('Hetzner Cloud')
            ->assertSee('UpCloud')
            ->assertDontSee('+49')
            ->assertDontSee('+358')
            ->assertSee('vendor/countries/flags/de.png')
            ->assertSee('vendor/countries/flags/se.png')
            ->assertSee('Falkenstein, Germany (FSN1)')
            ->assertSee('Stockholm, Sweden (SE-STO1)')
            ->assertDontSee('SSH user')
            ->assertDontSee('SSH key');
    }

    public function test_list_page_shows_provider_lifecycle_indicator_colors(): void
    {
        $viewer = User::factory()->viewer()->create();

        Server::create([
            'name' => 'Running Provider Host',
            'slug' => 'running-provider-host',
            'host' => 'running.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'provisioning_source' => 'hetzner_cloud',
            'provider_server_id' => '101',
            'provider_metadata_json' => ['status' => 'running'],
            'has_docker' => false,
            'is_active' => true,
        ]);

        Server::create([
            'name' => 'Deleted Provider Host',
            'slug' => 'deleted-provider-host',
            'host' => 'deleted.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'provisioning_source' => 'upcloud',
            'provider_server_id' => '202',
            'provisioning_state' => 'deleted',
            'provider_metadata_json' => ['state' => 'stopped'],
            'has_docker' => false,
            'is_active' => true,
        ]);

        Server::create([
            'name' => 'Pending Provider Host',
            'slug' => 'pending-provider-host',
            'host' => 'pending.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'provisioning_source' => 'upcloud',
            'provider_server_id' => '303',
            'provider_metadata_json' => ['state' => 'maintenance'],
            'has_docker' => false,
            'is_active' => true,
        ]);

        $this->signInToPanel($viewer);

        Livewire::test(ListServers::class)
            ->assertSee('Running Provider Host')
            ->assertSee('Deleted Provider Host')
            ->assertSee('Pending Provider Host')
            ->assertSee('bg-success-500')
            ->assertSee('bg-danger-500')
            ->assertSee('bg-warning-500')
            ->assertSee('title="Running"', false)
            ->assertSee('title="Deleted"', false)
            ->assertSee('title="Maintenance"', false);
    }

    public function test_list_page_builds_provider_actions_from_the_provider_catalog(): void
    {
        $admin = User::factory()->admin()->create();

        $this->signInToPanel($admin);

        Livewire::test(ListServers::class)
            ->assertSee('Adopt')
            ->assertSee('Provision')
            ->assertActionExists('adoptHetznerCloudServer')
            ->assertActionExists('adoptUpcloudServer')
            ->assertActionExists('provisionHetznerCloudServer')
            ->assertActionExists('provisionUpcloudServer')
            ->assertSee('Hetzner Cloud')
            ->assertSee('UpCloud')
            ->assertDontSee('Provision Linode server');
    }

    public function test_list_page_shows_pending_discovered_server_notice_and_modal_contents(): void
    {
        $admin = User::factory()->admin()->create();
        SshKey::create([
            'name' => 'Discovery key',
            'slug' => 'discovery-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:discovery-key',
            'public_key' => 'ssh-ed25519 AAAAC3NzaDiscovery discovery@example',
            'private_key_reference' => '/secure/keys/discovery',
            'storage_driver' => 'system_path',
            'generated_by_system' => false,
            'is_active' => true,
        ]);

        $discovered = DiscoveredProviderServer::create([
            'provider_key' => 'hetzner_cloud',
            'provider_server_id' => '123456',
            'server_name' => 'Discovered Hetzner',
            'preferred_host' => '203.0.113.50',
            'public_ipv4' => '203.0.113.50',
            'region' => 'fsn1',
            'image' => 'ubuntu-24.04',
            'provider_status' => 'running',
            'first_discovered_at' => now(),
            'last_seen_at' => now(),
        ]);

        $this->signInToPanel($admin);

        $component = Livewire::test(ListServers::class)
            ->assertSee('You have 1 discovered servers')
            ->assertActionExists('reviewDiscoveredServers');

        $this->assertSame([
            [
                'id' => (string) $discovered->getKey(),
                'name' => 'Discovered Hetzner',
                'provider' => 'Hetzner Cloud',
                'host' => '203.0.113.50',
                'location' => 'FSN1',
                'image' => 'ubuntu-24.04',
                'status' => 'running',
                'actionable' => true,
                'reason' => null,
            ],
        ], $component->instance()->pendingDiscoveredServers());
    }

    public function test_list_page_exposes_requested_filters(): void
    {
        $viewer = User::factory()->viewer()->create();

        $this->signInToPanel($viewer);

        Livewire::test(ListServers::class)
            ->assertTableFilterExists('status')
            ->assertTableFilterExists('is_active')
            ->assertTableFilterExists('has_docker')
            ->assertTableFilterExists('country')
            ->assertTableFilterExists('provisioning_source')
            ->assertTableFilterExists('environment');
    }

    public function test_list_page_filters_servers_by_status_provider_country_and_environment(): void
    {
        Carbon::setTestNow('2026-04-11 12:00:00');

        $viewer = User::factory()->viewer()->create();

        $freshServer = Server::create([
            'name' => 'Fresh UpCloud Prod',
            'slug' => 'fresh-upcloud-prod',
            'host' => 'fresh.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'provisioning_source' => 'upcloud',
            'provider_server_id' => 'upcloud-100',
            'provider_metadata_json' => [
                'zone' => 'SE-STO1',
                'state' => 'started',
            ],
            'has_docker' => true,
            'is_active' => true,
        ]);

        ServerStatus::create([
            'server_id' => $freshServer->getKey(),
            'os_name' => 'Ubuntu',
            'os_version' => '24.04',
            'kernel_version' => '6.8.0',
            'uptime_seconds' => 3600,
            'cpu_load_1' => 0.10,
            'cpu_load_5' => 0.20,
            'cpu_load_15' => 0.30,
            'memory_total_mb' => 2048,
            'memory_used_mb' => 512,
            'disk_total_kb' => 1048576,
            'disk_used_kb' => 524288,
            'filesystem' => '/dev/vda1',
            'mount_point' => '/',
            'collected_at' => now()->subMinutes(5),
        ]);

        $staleServer = Server::create([
            'name' => 'Stale Hetzner Lab',
            'slug' => 'stale-hetzner-lab',
            'host' => 'stale.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'environment' => 'lab',
            'provisioning_source' => 'hetzner_cloud',
            'provider_server_id' => 'hetzner-200',
            'provider_metadata_json' => [
                'datacenter' => [
                    'location' => [
                        'name' => 'fsn1',
                    ],
                ],
                'status' => 'running',
            ],
            'has_docker' => false,
            'is_active' => false,
        ]);

        ServerStatus::create([
            'server_id' => $staleServer->getKey(),
            'os_name' => 'Ubuntu',
            'os_version' => '24.04',
            'kernel_version' => '6.8.0',
            'uptime_seconds' => 7200,
            'cpu_load_1' => 0.15,
            'cpu_load_5' => 0.25,
            'cpu_load_15' => 0.35,
            'memory_total_mb' => 2048,
            'memory_used_mb' => 640,
            'disk_total_kb' => 1048576,
            'disk_used_kb' => 600000,
            'filesystem' => '/dev/vda1',
            'mount_point' => '/',
            'collected_at' => now()->subMinutes(25),
        ]);

        $missingServer = Server::create([
            'name' => 'Missing Manual Home',
            'slug' => 'missing-manual-home',
            'host' => 'missing.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'environment' => 'home',
            'provisioning_source' => 'manual',
            'has_docker' => true,
            'is_active' => true,
        ]);

        $this->signInToPanel($viewer);

        Livewire::test(ListServers::class)
            ->filterTable('status', 'fresh')
            ->assertCanSeeTableRecords([$freshServer])
            ->assertCanNotSeeTableRecords([$staleServer, $missingServer])
            ->resetTableFilters()
            ->filterTable('status', 'stale')
            ->assertCanSeeTableRecords([$staleServer])
            ->assertCanNotSeeTableRecords([$freshServer, $missingServer])
            ->resetTableFilters()
            ->filterTable('status', 'missing')
            ->assertCanSeeTableRecords([$missingServer])
            ->assertCanNotSeeTableRecords([$freshServer, $staleServer])
            ->resetTableFilters()
            ->filterTable('is_active', true)
            ->assertCanSeeTableRecords([$freshServer, $missingServer])
            ->assertCanNotSeeTableRecords([$staleServer])
            ->resetTableFilters()
            ->filterTable('has_docker', true)
            ->assertCanSeeTableRecords([$freshServer, $missingServer])
            ->assertCanNotSeeTableRecords([$staleServer])
            ->resetTableFilters()
            ->filterTable('provisioning_source', 'upcloud')
            ->assertCanSeeTableRecords([$freshServer])
            ->assertCanNotSeeTableRecords([$staleServer, $missingServer])
            ->resetTableFilters()
            ->filterTable('environment', 'lab')
            ->assertCanSeeTableRecords([$staleServer])
            ->assertCanNotSeeTableRecords([$freshServer, $missingServer])
            ->resetTableFilters()
            ->filterTable('country', ['isActive' => true, 'value' => 'DE'])
            ->assertCanSeeTableRecords([$staleServer])
            ->assertCanNotSeeTableRecords([$freshServer, $missingServer])
            ->resetTableFilters()
            ->filterTable('status', 'fresh')
            ->filterTable('is_active', true)
            ->filterTable('has_docker', true)
            ->filterTable('country', ['isActive' => true, 'value' => 'SE'])
            ->filterTable('provisioning_source', 'upcloud')
            ->filterTable('environment', 'prod')
            ->assertCanSeeTableRecords([$freshServer])
            ->assertCanNotSeeTableRecords([$staleServer, $missingServer]);
    }

    public function test_admin_can_access_the_hetzner_provisioning_page(): void
    {
        $admin = User::factory()->admin()->create();

        $systemImages = [
            [
                'name' => 'ubuntu-24.04',
                'description' => 'Ubuntu 24.04',
                'os_flavor' => 'ubuntu',
                'os_version' => '24.04',
                'architecture' => 'x86',
                'deprecated' => false,
            ],
        ];
        $appImages = [
            [
                'name' => 'docker-ce',
                'description' => 'docker-ce',
                'architecture' => 'x86',
            ],
        ];

        $catalog = \Mockery::mock(HetznerCloudCatalogService::class);
        $catalog->shouldReceive('serverTypes')->andReturn([
            [
                'name' => 'cpx21',
                'description' => 'CPX 21',
                'cpu_type' => 'shared',
                'category' => 'regular_purpose',
                'architecture' => 'x86',
                'prices' => [
                    ['location' => 'nbg1', 'included_traffic' => 1, 'price_hourly' => ['gross' => '0.02'], 'price_monthly' => ['gross' => '11.86']],
                ],
            ],
        ]);
        $catalog->shouldReceive('systemImages')->andReturn($systemImages);
        $catalog->shouldReceive('appImages')->andReturn($appImages);
        $catalog->shouldReceive('networks')->andReturn([
            [
                'id' => 456,
                'name' => 'core-eu',
                'ip_range' => '10.0.0.0/16',
                'network_zone' => 'eu-central',
                'subnets' => [
                    ['network_zone' => 'eu-central'],
                ],
            ],
        ]);
        $catalog->shouldReceive('serverTypeRow')->andReturn([
            'name' => 'CPX21',
            'code' => 'cpx21',
            'cpu_type' => 'shared',
            'cpu_type_label' => 'Shared resources',
            'category' => 'regular_purpose',
            'category_label' => 'Regular performance',
            'architecture' => 'x86',
            'architecture_label' => 'x86',
            'cores' => 3,
            'memory_gb' => 4.0,
            'disk_gb' => 80,
            'traffic_tb' => 20.0,
            'price_hourly_gross' => 0.008,
            'price_monthly_gross' => 11.86,
            'price_location' => 'FSN1',
        ]);
        $catalog->shouldReceive('serverTypeDetails')->andReturn('Choose a server type to see CPU, memory, storage, traffic, and pricing details.');
        $this->app->instance(HetznerCloudCatalogService::class, $catalog);

        $this->signInToPanel($admin);

        Livewire::test(ProvisionHetznerServer::class)
            ->assertStatus(200)
            ->assertSee('Server type')
            ->assertSee('Shared resources')
            ->assertSee('Regular performance')
            ->assertSee('Location')
            ->assertSee('Nuremberg')
            ->assertSee('Image')
            ->assertSee('OS images')
            ->assertSee('Apps')
            ->assertSee('Networking')
            ->assertSee('core-eu')
            ->assertSee('SSH access')
            ->assertSee('Ubuntu')
            ->assertSee('CPX21')
            ->assertSee('EUR 0,008')
            ->assertSee('Choose a server type to see CPU, memory, storage, traffic, and pricing details.');
    }

    public function test_admin_can_access_the_hetzner_adoption_page(): void
    {
        $admin = User::factory()->admin()->create();

        $adoption = \Mockery::mock(ServerAdoptionManager::class);
        $adoption->shouldReceive('listServers')
            ->zeroOrMoreTimes()
            ->with('hetzner_cloud')
            ->andReturn([
                new AdoptableServerData(
                    providerKey: 'hetzner_cloud',
                    providerServerId: '123456',
                    serverName: 'existing-web-01',
                    preferredHost: '203.0.113.21',
                    publicIpv4: '203.0.113.21',
                    publicIpv6: '2001:db8::21',
                    privateNetworks: ['10.0.0.5'],
                    region: 'fsn1',
                    image: 'ubuntu-24.04',
                    instanceType: 'cx22',
                    status: 'running',
                    providerMetadata: ['id' => 123456],
                ),
            ]);
        $this->app->instance(ServerAdoptionManager::class, $adoption);

        $this->signInToPanel($admin);

        Livewire::test(AdoptHetznerServer::class)
            ->assertStatus(200)
            ->assertSee('Existing Hetzner server')
            ->assertSee('existing-web-01')
            ->assertSee('203.0.113.21')
            ->assertSee('Adopt Hetzner server');
    }

    public function test_admin_can_access_the_upcloud_adoption_page(): void
    {
        $admin = User::factory()->admin()->create();

        $adoption = \Mockery::mock(ServerAdoptionManager::class);
        $adoption->shouldReceive('listServers')
            ->zeroOrMoreTimes()
            ->with('upcloud')
            ->andReturn([
                new AdoptableServerData(
                    providerKey: 'upcloud',
                    providerServerId: '00c78863-db86-44ea-af70-d6edc4d162bf',
                    serverName: 'existing-upcloud-01',
                    preferredHost: '198.51.100.31',
                    publicIpv4: '198.51.100.31',
                    publicIpv6: '2001:db8::31',
                    privateNetworks: ['10.20.0.5'],
                    region: 'se-sto1',
                    image: 'Ubuntu 24.04',
                    instanceType: '2xCPU-4GB',
                    status: 'started',
                    providerMetadata: ['uuid' => '00c78863-db86-44ea-af70-d6edc4d162bf'],
                ),
            ]);
        $this->app->instance(ServerAdoptionManager::class, $adoption);

        $this->signInToPanel($admin);

        Livewire::test(AdoptUpcloudServer::class)
            ->assertStatus(200)
            ->assertSee('Existing UpCloud server')
            ->assertSee('existing-upcloud-01')
            ->assertSee('198.51.100.31')
            ->assertSee('Adopt UpCloud server');
    }

    public function test_admin_can_switch_to_app_images_on_the_provisioning_page(): void
    {
        $admin = User::factory()->admin()->create();

        $catalog = \Mockery::mock(HetznerCloudCatalogService::class);
        $catalog->shouldReceive('serverTypes')->andReturn([
            [
                'name' => 'cpx21',
                'description' => 'CPX 21',
                'cpu_type' => 'shared',
                'category' => 'regular_purpose',
                'architecture' => 'x86',
                'prices' => [
                    ['location' => 'nbg1', 'included_traffic' => 1, 'price_hourly' => ['gross' => '0.02'], 'price_monthly' => ['gross' => '11.86']],
                ],
            ],
        ]);
        $catalog->shouldReceive('systemImages')->andReturn([
            [
                'name' => 'ubuntu-24.04',
                'description' => 'Ubuntu 24.04',
                'os_flavor' => 'ubuntu',
                'os_version' => '24.04',
                'architecture' => 'x86',
                'deprecated' => false,
            ],
        ]);
        $catalog->shouldReceive('appImages')->andReturn([
            [
                'name' => 'docker-ce',
                'description' => 'docker-ce',
                'architecture' => 'x86',
            ],
        ]);
        $catalog->shouldReceive('networks')->andReturn([]);
        $catalog->shouldReceive('serverTypeRow')->andReturn([
            'name' => 'CPX21',
            'code' => 'cpx21',
            'cpu_type' => 'shared',
            'cpu_type_label' => 'Shared resources',
            'category' => 'regular_purpose',
            'category_label' => 'Regular performance',
            'architecture' => 'x86',
            'architecture_label' => 'x86',
            'cores' => 3,
            'memory_gb' => 4.0,
            'disk_gb' => 80,
            'traffic_tb' => 20.0,
            'price_hourly_gross' => 0.008,
            'price_monthly_gross' => 11.86,
            'price_location' => 'FSN1',
        ]);
        $catalog->shouldReceive('serverTypeDetails')->andReturn('Choose a server type to see CPU, memory, storage, traffic, and pricing details.');
        $this->app->instance(HetznerCloudCatalogService::class, $catalog);

        $this->signInToPanel($admin);

        Livewire::test(ProvisionHetznerServer::class)
            ->call('selectImageSelectionType', 'app')
            ->assertSet('imageSelectionType', 'app')
            ->assertSet('image', 'docker-ce');
    }

    public function test_selecting_a_category_auto_selects_the_first_available_architecture(): void
    {
        $admin = User::factory()->admin()->create();

        $systemImages = [
            [
                'name' => 'ubuntu-24.04',
                'description' => 'Ubuntu 24.04',
                'os_flavor' => 'ubuntu',
                'os_version' => '24.04',
                'architecture' => 'x86',
                'deprecated' => false,
            ],
            [
                'name' => 'ubuntu-24.04',
                'description' => 'Ubuntu 24.04',
                'os_flavor' => 'ubuntu',
                'os_version' => '24.04',
                'architecture' => 'arm',
                'deprecated' => false,
            ],
        ];
        $appImages = [
            [
                'name' => 'docker-ce',
                'description' => 'docker-ce',
                'architecture' => 'x86',
            ],
            [
                'name' => 'docker-ce',
                'description' => 'docker-ce',
                'architecture' => 'arm',
            ],
        ];

        $catalog = \Mockery::mock(HetznerCloudCatalogService::class);
        $catalog->shouldReceive('serverTypes')->andReturn([
            [
                'name' => 'cpx21',
                'description' => 'CPX 21',
                'cpu_type' => 'shared',
                'category' => 'regular_purpose',
                'architecture' => 'x86',
                'prices' => [
                    ['location' => 'fsn1', 'included_traffic' => 1, 'price_hourly' => ['gross' => '0.02'], 'price_monthly' => ['gross' => '11.86']],
                ],
            ],
            [
                'name' => 'cax11',
                'description' => 'CAX 11',
                'cpu_type' => 'shared',
                'category' => 'cpu_optimized',
                'architecture' => 'arm64',
                'prices' => [
                    ['location' => 'nbg1', 'included_traffic' => 1, 'price_hourly' => ['gross' => '0.02'], 'price_monthly' => ['gross' => '11.86']],
                ],
            ],
        ]);
        $catalog->shouldReceive('systemImages')->andReturn($systemImages);
        $catalog->shouldReceive('appImages')->andReturn($appImages);
        $catalog->shouldReceive('networks')->andReturn([]);
        $catalog->shouldReceive('serverTypeRow')->andReturnUsing(function (array $serverType): array {
            $architecture = $serverType['architecture'];

            return [
                'name' => strtoupper($serverType['name']),
                'code' => $serverType['name'],
                'cpu_type' => $serverType['cpu_type'],
                'cpu_type_label' => 'Shared resources',
                'category' => $serverType['category'],
                'category_label' => $serverType['category'] === 'cpu_optimized' ? 'Cost-optimized' : 'Regular performance',
                'architecture' => $architecture,
                'architecture_label' => $architecture === 'arm64' ? 'Arm64 (Ampere)' : 'x86 (Intel/AMD)',
                'cores' => 2,
                'memory_gb' => 4.0,
                'disk_gb' => 40,
                'traffic_tb' => 20.0,
                'price_hourly_gross' => 0.02,
                'price_monthly_gross' => 11.86,
                'price_location' => 'FSN1',
            ];
        });
        $catalog->shouldReceive('serverTypeDetails')->andReturn('Choose a server type to see CPU, memory, storage, traffic, and pricing details.');
        $this->app->instance(HetznerCloudCatalogService::class, $catalog);

        $this->signInToPanel($admin);

        Livewire::test(ProvisionHetznerServer::class)
            ->call('selectCategory', 'shared', 'regular_purpose')
            ->assertSet('categoryFilter', 'regular_purpose')
            ->assertSet('architectureFilter', 'x86')
            ->assertSet('location', 'fsn1')
            ->call('selectCategory', 'shared', 'cpu_optimized')
            ->assertSet('categoryFilter', 'cpu_optimized')
            ->assertSet('location', 'nbg1')
            ->assertSet('architectureFilter', 'arm64');
    }

    public function test_server_rows_remain_visible_but_unavailable_rows_are_disabled_for_the_selected_location(): void
    {
        $admin = User::factory()->admin()->create();

        $catalog = \Mockery::mock(HetznerCloudCatalogService::class);
        $systemImages = [
            [
                'name' => 'ubuntu-24.04',
                'description' => 'Ubuntu 24.04',
                'os_flavor' => 'ubuntu',
                'os_version' => '24.04',
                'architecture' => 'x86',
                'deprecated' => false,
            ],
        ];
        $catalog->shouldReceive('serverTypes')->andReturn([
            [
                'name' => 'cx23',
                'description' => 'CX 23',
                'cpu_type' => 'shared',
                'category' => 'cost_optimized',
                'architecture' => 'x86',
                'prices' => [
                    ['location' => 'nbg1', 'included_traffic' => 1, 'price_hourly' => ['gross' => '0.02'], 'price_monthly' => ['gross' => '4.99']],
                ],
            ],
            [
                'name' => 'cx33',
                'description' => 'CX 33',
                'cpu_type' => 'shared',
                'category' => 'cost_optimized',
                'architecture' => 'x86',
                'prices' => [
                    ['location' => 'hel1', 'included_traffic' => 1, 'price_hourly' => ['gross' => '0.02'], 'price_monthly' => ['gross' => '8.11']],
                ],
            ],
        ]);
        $catalog->shouldReceive('systemImages')->andReturn($systemImages);
        $catalog->shouldReceive('appImages')->andReturn([]);
        $catalog->shouldReceive('networks')->andReturn([]);
        $catalog->shouldReceive('serverTypeRow')->andReturnUsing(function (array $serverType, ?string $location = null): array {
            $price = collect($serverType['prices'])->firstWhere('location', $location) ?? collect($serverType['prices'])->first();
            $architecture = $serverType['architecture'] === 'arm64' ? 'Arm64 (Ampere)' : 'x86 (Intel/AMD)';

            return [
                'name' => strtoupper($serverType['name']),
                'code' => $serverType['name'],
                'cpu_type' => 'shared',
                'cpu_type_label' => 'Shared resources',
                'category' => 'cpu_optimized',
                'category_label' => 'Cost-optimized',
                'architecture' => $serverType['architecture'],
                'architecture_label' => $architecture,
                'cores' => 2,
                'memory_gb' => 4.0,
                'disk_gb' => 40,
                'traffic_tb' => 20.0,
                'price_hourly_gross' => (float) data_get($price, 'price_hourly.gross'),
                'price_monthly_gross' => (float) data_get($price, 'price_monthly.gross'),
                'price_location' => strtoupper((string) data_get($price, 'location')),
            ];
        });
        $catalog->shouldReceive('serverTypeDetails')->andReturn('Choose a server type to see CPU, memory, storage, traffic, and pricing details.');
        $this->app->instance(HetznerCloudCatalogService::class, $catalog);

        $this->signInToPanel($admin);

        $component = Livewire::test(ProvisionHetznerServer::class)
            ->call('selectCategory', 'shared', 'cpu_optimized')
            ->assertSet('location', 'nbg1');

        $rows = $component->instance()->getServerTypeRows();

        $this->assertCount(2, $rows);
        $this->assertSame('cx23', $rows[0]['code']);
        $this->assertTrue($rows[0]['available_in_location']);
        $this->assertSame('cx33', $rows[1]['code']);
        $this->assertFalse($rows[1]['available_in_location']);

        $component->call('selectServerType', 'cx33')
            ->assertSet('serverType', null)
            ->call('selectLocation', 'hel1')
            ->call('selectServerType', 'cx33')
            ->assertSet('serverType', 'cx33');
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
                'provisioning_source' => 'hetzner_cloud',
                'provider_server_id' => 'srv-001',
                'provisioning_state' => 'bootstrap_pending',
                'provider_metadata_json' => json_encode(['region' => 'fsn1', 'image' => 'ubuntu-24.04']),
                'host' => 'docker-gateway.example.internal',
                'port' => 2222,
                'connection_type' => 'ssh',
                'ssh_user' => 'nodepilot',
                'runtime_telemetry_transport' => 'push',
                'runtime_telemetry_token' => 'agent-token',
                'ssh_key_id' => $sshKey->id,
                'environment' => 'prod',
                'provisioned_at' => '2026-04-06T10:00',
                'managed_at' => '2026-04-06T10:15',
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
            'provisioning_source' => 'hetzner_cloud',
            'provider_server_id' => 'srv-001',
            'provisioning_state' => 'bootstrap_pending',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'ssh_key_id' => $sshKey->id,
            'runtime_telemetry_transport' => 'push',
            'has_docker' => false,
        ]);

        $server = Server::query()->where('slug', 'docker-gateway')->firstOrFail();

        $this->assertSame('agent-token', $server->runtime_telemetry_token);
        $this->assertSame(['region' => 'fsn1', 'image' => 'ubuntu-24.04'], $server->provider_metadata_json);
        $this->assertSame('2026-04-06 10:00:00', $server->provisioned_at?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-04-06 10:15:00', $server->managed_at?->format('Y-m-d H:i:s'));
    }

    public function test_viewer_cannot_access_the_hetzner_provisioning_page(): void
    {
        $viewer = User::factory()->viewer()->create();

        $this->signInToPanel($viewer);

        Livewire::test(ProvisionHetznerServer::class)
            ->assertStatus(403);
    }

    public function test_viewer_cannot_access_the_hetzner_adoption_page(): void
    {
        $viewer = User::factory()->viewer()->create();

        $this->signInToPanel($viewer);

        Livewire::test(AdoptHetznerServer::class)
            ->assertStatus(403);
    }

    public function test_admin_can_provision_a_hetzner_server_from_the_full_page(): void
    {
        $admin = User::factory()->admin()->create();
        Queue::fake();
        $sshKey = SshKey::create([
            'name' => 'Hetzner bootstrap key',
            'slug' => 'hetzner-bootstrap-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:hetzner-bootstrap-key',
            'public_key' => 'ssh-ed25519 AAAAC3NzaHetznerBootstrap bootstrap@example',
            'private_key_reference' => '/secure/keys/hetzner-bootstrap',
            'storage_driver' => 'system_path',
            'generated_by_system' => false,
            'is_active' => true,
        ]);

        ProviderCredential::create([
            'name' => 'Hetzner Primary',
            'slug' => 'hetzner-primary',
            'provider_key' => 'hetzner_cloud',
            'credential_type' => 'api_token',
            'account_label' => 'Main account',
            'credentials_json' => ['token' => 'hcloud-secret-token'],
            'is_active' => true,
        ]);

        $catalog = \Mockery::mock(HetznerCloudCatalogService::class);
        $availableServerTypes = [
            [
                'name' => 'cx22',
                'description' => 'CX 22',
                'cpu_type' => 'shared',
                'category' => 'regular_purpose',
                'architecture' => 'x86',
                'prices' => [
                    ['location' => 'fsn1', 'included_traffic' => 1, 'price_hourly' => ['gross' => '0.01'], 'price_monthly' => ['gross' => '7.49']],
                ],
            ],
        ];
        $catalog->shouldReceive('serverTypes')->andReturn($availableServerTypes);
        $catalog->shouldReceive('refreshServerTypes')->andReturn($availableServerTypes);
        $catalog->shouldReceive('systemImages')->andReturn([
            [
                'name' => 'ubuntu-24.04',
                'description' => 'Ubuntu 24.04',
                'os_flavor' => 'ubuntu',
                'os_version' => '24.04',
                'architecture' => 'x86',
                'deprecated' => false,
            ],
        ]);
        $catalog->shouldReceive('appImages')->andReturn([]);
        $catalog->shouldReceive('networks')->andReturn([
            [
                'id' => 456,
                'name' => 'core-eu',
                'ip_range' => '10.0.0.0/16',
                'network_zone' => 'eu-central',
                'subnets' => [
                    ['network_zone' => 'eu-central'],
                ],
            ],
        ]);
        $catalog->shouldReceive('serverTypeRow')->andReturn([
            'name' => 'CX22',
            'code' => 'cx22',
            'cpu_type' => 'shared',
            'cpu_type_label' => 'Shared resources',
            'category' => 'regular_purpose',
            'category_label' => 'Regular performance',
            'architecture' => 'x86',
            'architecture_label' => 'x86',
            'cores' => 2,
            'memory_gb' => 4.0,
            'disk_gb' => 40,
            'traffic_tb' => 20.0,
            'price_hourly_gross' => 0.01,
            'price_monthly_gross' => 7.49,
            'price_location' => 'ASH',
        ]);
        $catalog->shouldReceive('serverTypeDetails')->andReturn('CX22 (CX 22)');
        $this->app->instance(HetznerCloudCatalogService::class, $catalog);

        $project = \Mockery::mock(HetznerCloudProjectService::class);
        $project->shouldReceive('ensureSshKeyExists')
            ->once()
            ->withArgs(fn (SshKey $selectedKey): bool => $selectedKey->is($sshKey))
            ->andReturn(['name' => 'nodepilot-bootstrap-key']);
        $this->app->instance(HetznerCloudProjectService::class, $project);

        Http::fake([
            'https://api.hetzner.cloud/v1/servers' => Http::response([
                'server' => [
                    'id' => 123456,
                    'name' => 'np-app-01',
                    'server_type' => ['name' => 'cx22'],
                    'image' => ['name' => 'ubuntu-24.04'],
                    'public_net' => [
                        'ipv4' => ['ip' => '203.0.113.21'],
                        'ipv6' => ['ip' => '2001:db8::21'],
                    ],
                    'private_net' => [],
                    'datacenter' => [
                        'location' => ['name' => 'fsn1'],
                    ],
                ],
            ], 201),
        ]);

        $this->signInToPanel($admin);

        Livewire::test(ProvisionHetznerServer::class)
            ->set('name', 'np-app-01')
            ->set('inventorySlug', 'np-app-01')
            ->set('environment', 'prod')
            ->set('sshKeyId', (string) $sshKey->getKey())
            ->set('serverType', 'cx22')
            ->set('image', 'ubuntu-24.04')
            ->set('location', 'fsn1')
            ->set('privateNetworkId', '456')
            ->set('sshUser', 'root')
            ->set('runtimeTelemetryTransport', 'push')
            ->set('runtimeTelemetryToken', 'bootstrap-token')
            ->set('description', 'Fresh Hetzner application host')
            ->call('provision');

        $server = Server::query()->where('slug', 'np-app-01')->firstOrFail();

        $this->assertSame('np-app-01', $server->name);
        $this->assertSame('hetzner_cloud', $server->provisioning_source);
        $this->assertSame('123456', $server->provider_server_id);
        $this->assertSame('awaiting_ssh', $server->provisioning_state);
        $this->assertSame('203.0.113.21', $server->host);
        $this->assertSame(22, $server->port);
        $this->assertSame('root', $server->ssh_user);
        $this->assertSame($sshKey->getKey(), $server->ssh_key_id);
        $this->assertSame('push', $server->runtime_telemetry_transport);
        $this->assertSame('bootstrap-token', $server->runtime_telemetry_token);
        $this->assertSame('prod', $server->environment);
        $this->assertNull($server->tags);
        $this->assertNotNull($server->provisioned_at);
        $this->assertSame('ubuntu-24.04', $server->provider_metadata_json['image']['name'] ?? null);

        $this->assertDatabaseHas('server_actions', [
            'server_id' => $server->getKey(),
            'user_id' => $admin->getKey(),
            'action_type' => 'server.provision',
            'status' => ServerAction::STATUS_SUCCEEDED,
        ]);

        Queue::assertPushed(InstallRuntimeTelemetryAgentJob::class, function (InstallRuntimeTelemetryAgentJob $job) use ($server, $admin): bool {
            return $job->server->is($server)
                && $job->user?->is($admin)
                && $job->performPackageUpgrade === true;
        });

        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://api.hetzner.cloud/v1/servers'
                && $request->hasHeader('Authorization', 'Bearer hcloud-secret-token')
                && $request['networks'] === [456]
                && $request['labels'] === [
                    'managed-by' => 'nodepilot',
                    'nodepilot-slug' => 'np-app-01',
                    'nodepilot-environment' => 'prod',
                ]
                && $request['ssh_keys'] === ['nodepilot-bootstrap-key'];
        });
    }

    public function test_provisioning_failure_does_not_create_a_misleading_inventory_record_from_the_full_page(): void
    {
        $admin = User::factory()->admin()->create();
        $sshKey = SshKey::create([
            'name' => 'Hetzner bootstrap key',
            'slug' => 'hetzner-bootstrap-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:hetzner-bootstrap-key',
            'public_key' => 'ssh-ed25519 AAAAC3NzaHetznerBootstrap bootstrap@example',
            'private_key_reference' => '/secure/keys/hetzner-bootstrap',
            'storage_driver' => 'system_path',
            'generated_by_system' => false,
            'is_active' => true,
        ]);

        $catalog = \Mockery::mock(HetznerCloudCatalogService::class);
        $availableServerTypes = [
            [
                'name' => 'cx22',
                'description' => 'CX 22',
                'cpu_type' => 'shared',
                'category' => 'regular_purpose',
                'architecture' => 'x86',
                'prices' => [
                    ['location' => 'fsn1', 'included_traffic' => 1, 'price_hourly' => ['gross' => '0.01'], 'price_monthly' => ['gross' => '7.49']],
                ],
            ],
        ];
        $catalog->shouldReceive('serverTypes')->andReturn($availableServerTypes);
        $catalog->shouldReceive('refreshServerTypes')->andReturn($availableServerTypes);
        $catalog->shouldReceive('systemImages')->andReturn([
            [
                'name' => 'ubuntu-24.04',
                'description' => 'Ubuntu 24.04',
                'os_flavor' => 'ubuntu',
                'os_version' => '24.04',
                'architecture' => 'x86',
                'deprecated' => false,
            ],
        ]);
        $catalog->shouldReceive('appImages')->andReturn([]);
        $catalog->shouldReceive('networks')->andReturn([]);
        $catalog->shouldReceive('serverTypeRow')->andReturn([
            'name' => 'CX22',
            'code' => 'cx22',
            'cpu_type' => 'shared',
            'cpu_type_label' => 'Shared resources',
            'category' => 'regular_purpose',
            'category_label' => 'Regular performance',
            'architecture' => 'x86',
            'architecture_label' => 'x86',
            'cores' => 2,
            'memory_gb' => 4.0,
            'disk_gb' => 40,
            'traffic_tb' => 20.0,
            'price_hourly_gross' => 0.01,
            'price_monthly_gross' => 7.49,
            'price_location' => 'ASH',
        ]);
        $catalog->shouldReceive('serverTypeDetails')->andReturn('CX22 (CX 22)');
        $this->app->instance(HetznerCloudCatalogService::class, $catalog);

        $project = \Mockery::mock(HetznerCloudProjectService::class);
        $project->shouldReceive('ensureSshKeyExists')
            ->once()
            ->withArgs(fn (SshKey $selectedKey): bool => $selectedKey->is($sshKey))
            ->andReturn(['name' => 'nodepilot-bootstrap-key']);
        $this->app->instance(HetznerCloudProjectService::class, $project);

        Http::fake([
            'https://api.hetzner.cloud/v1/servers' => Http::response([
                'error' => [
                    'message' => 'invalid input',
                ],
            ], 422),
        ]);

        $this->signInToPanel($admin);

        Livewire::test(ProvisionHetznerServer::class)
            ->set('name', 'np-failed-01')
            ->set('inventorySlug', 'np-failed-01')
            ->set('environment', 'prod')
            ->set('sshKeyId', (string) $sshKey->getKey())
            ->set('serverType', 'cx22')
            ->set('image', 'ubuntu-24.04')
            ->set('location', 'fsn1')
            ->set('sshUser', 'root')
            ->set('runtimeTelemetryTransport', 'ssh')
            ->call('provision');

        $this->assertDatabaseMissing('servers', [
            'slug' => 'np-failed-01',
        ]);
    }

    public function test_provisioning_reclassifies_location_rejection_as_stale_availability_from_the_full_page(): void
    {
        $admin = User::factory()->admin()->create();
        $sshKey = SshKey::create([
            'name' => 'Hetzner bootstrap key',
            'slug' => 'hetzner-bootstrap-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:hetzner-bootstrap-key',
            'public_key' => 'ssh-ed25519 AAAAC3NzaHetznerBootstrap bootstrap@example',
            'private_key_reference' => '/secure/keys/hetzner-bootstrap',
            'storage_driver' => 'system_path',
            'generated_by_system' => false,
            'is_active' => true,
        ]);

        $catalog = \Mockery::mock(HetznerCloudCatalogService::class);
        $availableServerTypes = [
            [
                'name' => 'cx22',
                'description' => 'CX 22',
                'cpu_type' => 'shared',
                'category' => 'regular_purpose',
                'architecture' => 'x86',
                'prices' => [
                    ['location' => 'fsn1', 'included_traffic' => 1, 'price_hourly' => ['gross' => '0.01'], 'price_monthly' => ['gross' => '7.49']],
                ],
            ],
        ];
        $catalog->shouldReceive('serverTypes')->andReturn($availableServerTypes);
        $catalog->shouldReceive('refreshServerTypes')->twice()->andReturn($availableServerTypes, []);
        $catalog->shouldReceive('systemImages')->andReturn([
            [
                'name' => 'ubuntu-24.04',
                'description' => 'Ubuntu 24.04',
                'os_flavor' => 'ubuntu',
                'os_version' => '24.04',
                'architecture' => 'x86',
                'deprecated' => false,
            ],
        ]);
        $catalog->shouldReceive('appImages')->andReturn([]);
        $catalog->shouldReceive('networks')->andReturn([]);
        $catalog->shouldReceive('serverTypeRow')->andReturn([
            'name' => 'CX22',
            'code' => 'cx22',
            'cpu_type' => 'shared',
            'cpu_type_label' => 'Shared resources',
            'category' => 'regular_purpose',
            'category_label' => 'Regular performance',
            'architecture' => 'x86',
            'architecture_label' => 'x86',
            'cores' => 2,
            'memory_gb' => 4.0,
            'disk_gb' => 40,
            'traffic_tb' => 20.0,
            'price_hourly_gross' => 0.01,
            'price_monthly_gross' => 7.49,
            'price_location' => 'FSN1',
        ]);
        $catalog->shouldReceive('serverTypeDetails')->andReturn('CX22 (CX 22)');
        $this->app->instance(HetznerCloudCatalogService::class, $catalog);

        $project = \Mockery::mock(HetznerCloudProjectService::class);
        $project->shouldReceive('ensureSshKeyExists')
            ->once()
            ->withArgs(fn (SshKey $selectedKey): bool => $selectedKey->is($sshKey))
            ->andReturn(['name' => 'nodepilot-bootstrap-key']);
        $this->app->instance(HetznerCloudProjectService::class, $project);

        $manager = \Mockery::mock(ProvisioningManager::class);
        $manager->shouldReceive('provisionServer')
            ->once()
            ->with('hetzner_cloud', \Mockery::on(function (array $payload): bool {
                return ($payload['server_type'] ?? null) === 'cx22'
                    && ($payload['location'] ?? null) === 'fsn1'
                    && ($payload['image'] ?? null) === 'ubuntu-24.04';
            }))
            ->andThrow(new ProvisioningException('Hetzner Cloud provisioning failed: unsupported location for server type'));
        $this->app->instance(ProvisioningManager::class, $manager);

        $this->signInToPanel($admin);

        Livewire::test(ProvisionHetznerServer::class)
            ->set('name', 'np-location-stale-01')
            ->set('inventorySlug', 'np-location-stale-01')
            ->set('environment', 'prod')
            ->set('sshKeyId', (string) $sshKey->getKey())
            ->set('serverType', 'cx22')
            ->set('image', 'ubuntu-24.04')
            ->set('location', 'fsn1')
            ->set('sshUser', 'root')
            ->set('runtimeTelemetryTransport', 'ssh')
            ->call('provision')
            ->assertHasErrors(['serverType'])
            ->assertSet('serverType', null);

        $this->assertDatabaseMissing('servers', [
            'slug' => 'np-location-stale-01',
        ]);

        Http::assertNothingSent();
    }

    public function test_admin_can_adopt_an_existing_hetzner_server_from_the_full_page(): void
    {
        $admin = User::factory()->admin()->create();
        Queue::fake();
        $sshKey = SshKey::create([
            'name' => 'Hetzner adopt key',
            'slug' => 'hetzner-adopt-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:hetzner-adopt-key',
            'public_key' => 'ssh-ed25519 AAAAC3NzaHetznerAdopt adopt@example',
            'private_key_reference' => '/secure/keys/hetzner-adopt',
            'storage_driver' => 'system_path',
            'generated_by_system' => false,
            'is_active' => true,
        ]);

        ProviderCredential::create([
            'name' => 'Hetzner Primary',
            'slug' => 'hetzner-primary',
            'provider_key' => 'hetzner_cloud',
            'credential_type' => 'api_token',
            'account_label' => 'Main account',
            'credentials_json' => ['token' => 'hcloud-secret-token'],
            'is_active' => true,
        ]);

        Http::fake([
            'https://api.hetzner.cloud/v1/servers*' => function ($request) {
                if (str_contains($request->url(), '/servers/123456')) {
                    if ($request->method() === 'PUT') {
                        return Http::response([
                            'server' => [
                                'id' => 123456,
                                'name' => 'existing-web-01',
                                'status' => 'running',
                                'created' => '2026-04-08T10:30:00+00:00',
                                'labels' => $request['labels'],
                                'server_type' => ['name' => 'cx22'],
                                'image' => ['name' => 'ubuntu-24.04'],
                                'public_net' => [
                                    'ipv4' => ['ip' => '203.0.113.21'],
                                    'ipv6' => ['ip' => '2001:db8::21'],
                                ],
                                'private_net' => [
                                    ['ip' => '10.0.0.5'],
                                ],
                                'datacenter' => [
                                    'location' => ['name' => 'fsn1'],
                                ],
                            ],
                        ], 200);
                    }

                    return Http::response([
                        'server' => [
                            'id' => 123456,
                            'name' => 'existing-web-01',
                            'status' => 'running',
                            'created' => '2026-04-08T10:30:00+00:00',
                            'server_type' => ['name' => 'cx22'],
                            'image' => ['name' => 'ubuntu-24.04'],
                            'public_net' => [
                                'ipv4' => ['ip' => '203.0.113.21'],
                                'ipv6' => ['ip' => '2001:db8::21'],
                            ],
                            'private_net' => [
                                ['ip' => '10.0.0.5'],
                            ],
                            'datacenter' => [
                                'location' => ['name' => 'fsn1'],
                            ],
                        ],
                    ], 200);
                }

                return Http::response([
                    'servers' => [
                        [
                            'id' => 123456,
                            'name' => 'existing-web-01',
                            'status' => 'running',
                            'created' => '2026-04-08T10:30:00+00:00',
                            'server_type' => ['name' => 'cx22'],
                            'image' => ['name' => 'ubuntu-24.04'],
                            'public_net' => [
                                'ipv4' => ['ip' => '203.0.113.21'],
                                'ipv6' => ['ip' => '2001:db8::21'],
                            ],
                            'private_net' => [
                                ['ip' => '10.0.0.5'],
                            ],
                            'datacenter' => [
                                'location' => ['name' => 'fsn1'],
                            ],
                        ],
                    ],
                    'meta' => [
                        'pagination' => [
                            'next_page' => null,
                        ],
                    ],
                ], 200);
            },
        ]);

        $this->signInToPanel($admin);

        Livewire::test(AdoptHetznerServer::class)
            ->call('selectExistingServer', '123456')
            ->assertSet('name', 'existing-web-01')
            ->assertSet('inventorySlug', 'existing-web-01')
            ->set('autoInstallPushAgentPackageUpgrade', false)
            ->set('environment', 'prod')
            ->set('sshKeyId', (string) $sshKey->getKey())
            ->set('sshUser', 'root')
            ->set('runtimeTelemetryTransport', 'push')
            ->set('runtimeTelemetryToken', 'adopt-token')
            ->call('adopt')
            ->assertHasNoErrors();

        $server = Server::query()->where('slug', 'existing-web-01')->firstOrFail();

        $this->assertSame('hetzner_cloud', $server->provisioning_source);
        $this->assertSame('123456', $server->provider_server_id);
        $this->assertSame('awaiting_ssh', $server->provisioning_state);
        $this->assertSame('203.0.113.21', $server->host);
        $this->assertSame('root', $server->ssh_user);
        $this->assertSame($sshKey->getKey(), $server->ssh_key_id);
        $this->assertSame('push', $server->runtime_telemetry_transport);
        $this->assertSame('adopt-token', $server->runtime_telemetry_token);
        $this->assertSame('2026-04-08 10:30:00', $server->provisioned_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('ubuntu-24.04', $server->provider_metadata_json['image']['name'] ?? null);
        $this->assertSame('nodepilot', $server->provider_metadata_json['labels']['managed-by'] ?? null);
        $this->assertSame('existing-web-01', $server->provider_metadata_json['labels']['nodepilot-slug'] ?? null);
        $this->assertSame('prod', $server->provider_metadata_json['labels']['nodepilot-environment'] ?? null);

        $this->assertDatabaseHas('server_actions', [
            'server_id' => $server->getKey(),
            'user_id' => $admin->getKey(),
            'action_type' => 'server.adopt',
            'status' => ServerAction::STATUS_SUCCEEDED,
        ]);

        Queue::assertPushed(InstallRuntimeTelemetryAgentJob::class, function (InstallRuntimeTelemetryAgentJob $job) use ($server, $admin): bool {
            return $job->server->is($server)
                && $job->user?->is($admin)
                && $job->performPackageUpgrade === false;
        });

        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/servers/123456')
            && $request->method() === 'PUT'
            && $request['labels'] === [
                'managed-by' => 'nodepilot',
                'nodepilot-slug' => 'existing-web-01',
                'nodepilot-environment' => 'prod',
            ]);
    }

    public function test_admin_can_adopt_an_existing_upcloud_server_from_the_full_page(): void
    {
        $admin = User::factory()->admin()->create();
        Queue::fake();
        $sshKey = SshKey::create([
            'name' => 'UpCloud adopt key',
            'slug' => 'upcloud-adopt-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:upcloud-adopt-key',
            'public_key' => 'ssh-ed25519 AAAAC3NzaUpCloudAdopt adopt@example',
            'private_key_reference' => '/secure/keys/upcloud-adopt',
            'storage_driver' => 'system_path',
            'generated_by_system' => false,
            'is_active' => true,
        ]);

        ProviderCredential::create([
            'name' => 'UpCloud Primary',
            'slug' => 'upcloud-primary',
            'provider_key' => 'upcloud',
            'credential_type' => 'api_token',
            'account_label' => 'Main account',
            'credentials_json' => ['token' => 'upcloud-secret-token'],
            'is_active' => true,
        ]);

        Http::fake(function ($request) {
            if ($request->method() === 'GET' && $request->url() === 'https://api.upcloud.com/1.3/server') {
                return Http::response([
                    'servers' => [
                        'server' => [
                            [
                                'uuid' => '00c78863-db86-44ea-af70-d6edc4d162bf',
                                'title' => 'existing-upcloud-01',
                                'state' => 'started',
                                'zone' => 'se-sto1',
                                'plan' => '2xCPU-4GB',
                                'labels' => ['label' => []],
                                'nodepilot' => [
                                    'image_name' => 'Ubuntu 24.04',
                                ],
                            ],
                        ],
                    ],
                ], 200);
            }

            if ($request->method() === 'GET' && $request->url() === 'https://api.upcloud.com/1.3/server/00c78863-db86-44ea-af70-d6edc4d162bf') {
                return Http::response([
                    'server' => [
                        'uuid' => '00c78863-db86-44ea-af70-d6edc4d162bf',
                        'title' => 'existing-upcloud-01',
                        'state' => 'started',
                        'zone' => 'se-sto1',
                        'plan' => '2xCPU-4GB',
                        'labels' => ['label' => []],
                        'ip_addresses' => [
                            'ip_address' => [
                                ['access' => 'public', 'address' => '198.51.100.31', 'family' => 'IPv4'],
                                ['access' => 'public', 'address' => '2001:db8::31', 'family' => 'IPv6'],
                            ],
                        ],
                        'nodepilot' => [
                            'image_name' => 'Ubuntu 24.04',
                        ],
                        'storage_devices' => [
                            'storage_device' => [
                                ['title' => 'Ubuntu 24.04'],
                            ],
                        ],
                    ],
                ], 200);
            }

            if ($request->method() === 'PUT' && $request->url() === 'https://api.upcloud.com/1.3/server/00c78863-db86-44ea-af70-d6edc4d162bf') {
                return Http::response([
                    'server' => [
                        'uuid' => '00c78863-db86-44ea-af70-d6edc4d162bf',
                        'title' => 'existing-upcloud-01',
                        'state' => 'started',
                        'zone' => 'se-sto1',
                        'plan' => '2xCPU-4GB',
                        'labels' => $request['server']['labels'] ?? ['label' => []],
                    ],
                ], 200);
            }

            return Http::response([], 404);
        });

        $this->signInToPanel($admin);

        Livewire::test(AdoptUpcloudServer::class)
            ->assertSee('existing-upcloud-01')
            ->assertSee('198.51.100.31')
            ->assertDontSee('No public IP address is available for SSH bootstrap.')
            ->call('selectExistingServer', '00c78863-db86-44ea-af70-d6edc4d162bf')
            ->assertSet('name', 'existing-upcloud-01')
            ->assertSet('inventorySlug', 'existing-upcloud-01')
            ->set('autoInstallPushAgentPackageUpgrade', false)
            ->set('environment', 'prod')
            ->set('sshKeyId', (string) $sshKey->getKey())
            ->set('sshUser', 'root')
            ->set('runtimeTelemetryTransport', 'push')
            ->set('runtimeTelemetryToken', 'adopt-token')
            ->call('adopt')
            ->assertHasNoErrors();

        $server = Server::query()->where('slug', 'existing-upcloud-01')->firstOrFail();

        $this->assertSame('upcloud', $server->provisioning_source);
        $this->assertSame('00c78863-db86-44ea-af70-d6edc4d162bf', $server->provider_server_id);
        $this->assertSame('awaiting_ssh', $server->provisioning_state);
        $this->assertSame('198.51.100.31', $server->host);
        $this->assertSame('root', $server->ssh_user);
        $this->assertSame($sshKey->getKey(), $server->ssh_key_id);
        $this->assertSame('push', $server->runtime_telemetry_transport);
        $this->assertSame('adopt-token', $server->runtime_telemetry_token);
        $this->assertNotNull($server->provisioned_at);
        $this->assertSame('Ubuntu 24.04', $server->provider_metadata_json['nodepilot']['image_name'] ?? null);
        $this->assertSame('nodepilot', $server->provider_metadata_json['nodepilot']['labels']['managed-by'] ?? null);
        $this->assertSame('existing-upcloud-01', $server->provider_metadata_json['nodepilot']['labels']['nodepilot-slug'] ?? null);
        $this->assertSame('prod', $server->provider_metadata_json['nodepilot']['labels']['nodepilot-environment'] ?? null);

        $this->assertDatabaseHas('server_actions', [
            'server_id' => $server->getKey(),
            'user_id' => $admin->getKey(),
            'action_type' => 'server.adopt',
            'status' => ServerAction::STATUS_SUCCEEDED,
        ]);

        Queue::assertPushed(InstallRuntimeTelemetryAgentJob::class, function (InstallRuntimeTelemetryAgentJob $job) use ($server, $admin): bool {
            return $job->server->is($server)
                && $job->user?->is($admin)
                && $job->performPackageUpgrade === false;
        });

        Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
            && $request->url() === 'https://api.upcloud.com/1.3/server/00c78863-db86-44ea-af70-d6edc4d162bf'
            && ($request['server']['labels']['label'] ?? null) === [
                ['key' => 'managed-by', 'value' => 'nodepilot'],
                ['key' => 'nodepilot-environment', 'value' => 'prod'],
                ['key' => 'nodepilot-slug', 'value' => 'existing-upcloud-01'],
            ]);
    }

    public function test_admin_can_add_a_discovered_hetzner_server_with_ssh_only_from_the_list_page(): void
    {
        Queue::fake();

        $admin = User::factory()->admin()->create();

        SshKey::create([
            'name' => 'Discovery key',
            'slug' => 'discovery-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:discovery-key',
            'public_key' => 'ssh-ed25519 AAAAC3NzaDiscovery discovery@example',
            'private_key_reference' => '/secure/keys/discovery',
            'storage_driver' => 'system_path',
            'generated_by_system' => false,
            'is_active' => true,
        ]);

        ProviderCredential::create([
            'name' => 'Hetzner Primary',
            'slug' => 'hetzner-primary',
            'provider_key' => 'hetzner_cloud',
            'credential_type' => 'api_token',
            'account_label' => 'Main account',
            'credentials_json' => ['token' => 'hcloud-secret-token'],
            'is_active' => true,
        ]);

        $discovered = DiscoveredProviderServer::create([
            'provider_key' => 'hetzner_cloud',
            'provider_server_id' => '123456',
            'server_name' => 'Discovered Hetzner',
            'preferred_host' => '203.0.113.50',
            'public_ipv4' => '203.0.113.50',
            'region' => 'fsn1',
            'image' => 'ubuntu-24.04',
            'provider_metadata_json' => [
                'id' => 123456,
                'name' => 'Discovered Hetzner',
                'created' => '2026-04-10T10:30:00+00:00',
                'labels' => [],
            ],
            'first_discovered_at' => now(),
            'last_seen_at' => now(),
        ]);

        Http::fake([
            'https://api.hetzner.cloud/v1/servers/123456' => Http::response([
                'server' => [
                    'id' => 123456,
                    'name' => 'Discovered Hetzner',
                    'created' => '2026-04-10T10:30:00+00:00',
                    'labels' => [
                        'managed-by' => 'nodepilot',
                        'nodepilot-slug' => 'discovered-hetzner',
                        'nodepilot-environment' => 'prod',
                    ],
                ],
            ], 200),
        ]);

        $this->signInToPanel($admin);

        Livewire::test(ListServers::class)
            ->call('addDiscoveredServer', (string) $discovered->getKey(), 'ssh')
            ->assertHasNoErrors();

        $server = Server::query()->where('provider_server_id', '123456')->firstOrFail();

        $this->assertSame('Discovered Hetzner', $server->name);
        $this->assertSame('discovered-hetzner', $server->slug);
        $this->assertSame('hetzner_cloud', $server->provisioning_source);
        $this->assertSame('awaiting_ssh', $server->provisioning_state);
        $this->assertSame('203.0.113.50', $server->host);
        $this->assertSame('root', $server->ssh_user);
        $this->assertSame('ssh', $server->runtime_telemetry_transport);
        $this->assertNull($server->runtime_telemetry_token);
        $this->assertSame('prod', $server->environment);
        $this->assertSame('nodepilot', $server->provider_metadata_json['labels']['managed-by'] ?? null);

        $discovered->refresh();
        $this->assertSame('adopted', $discovered->resolution);
        $this->assertNotNull($discovered->resolved_at);
        $this->assertSame($server->getKey(), $discovered->adopted_server_id);

        $this->assertDatabaseHas('server_actions', [
            'server_id' => $server->getKey(),
            'user_id' => $admin->getKey(),
            'action_type' => 'server.adopt',
            'status' => ServerAction::STATUS_SUCCEEDED,
        ]);

        Queue::assertNothingPushed();
    }

    public function test_admin_can_add_a_discovered_upcloud_server_with_push_script_from_the_list_page(): void
    {
        Queue::fake();

        $admin = User::factory()->admin()->create();

        SshKey::create([
            'name' => 'Discovery key',
            'slug' => 'discovery-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:discovery-key',
            'public_key' => 'ssh-ed25519 AAAAC3NzaDiscovery discovery@example',
            'private_key_reference' => '/secure/keys/discovery',
            'storage_driver' => 'system_path',
            'generated_by_system' => false,
            'is_active' => true,
        ]);

        ProviderCredential::create([
            'name' => 'UpCloud Primary',
            'slug' => 'upcloud-primary',
            'provider_key' => 'upcloud',
            'credential_type' => 'api_token',
            'account_label' => 'Main account',
            'credentials_json' => ['token' => 'upcloud-secret-token'],
            'is_active' => true,
        ]);

        $discovered = DiscoveredProviderServer::create([
            'provider_key' => 'upcloud',
            'provider_server_id' => '00c78863-db86-44ea-af70-d6edc4d162bf',
            'server_name' => 'Discovered UpCloud',
            'preferred_host' => '198.51.100.31',
            'public_ipv4' => '198.51.100.31',
            'region' => 'se-sto1',
            'image' => 'Ubuntu 24.04',
            'provider_metadata_json' => [
                'uuid' => '00c78863-db86-44ea-af70-d6edc4d162bf',
                'title' => 'Discovered UpCloud',
                'nodepilot' => [
                    'labels' => [],
                ],
            ],
            'first_discovered_at' => now(),
            'last_seen_at' => now(),
        ]);

        Http::fake(function ($request) {
            if ($request->method() === 'GET' && $request->url() === 'https://api.upcloud.com/1.3/server/00c78863-db86-44ea-af70-d6edc4d162bf') {
                return Http::response([
                    'server' => [
                        'uuid' => '00c78863-db86-44ea-af70-d6edc4d162bf',
                        'title' => 'Discovered UpCloud',
                        'state' => 'started',
                        'zone' => 'se-sto1',
                        'labels' => [
                            'label' => [
                                ['key' => 'managed-by', 'value' => 'nodepilot'],
                                ['key' => 'nodepilot-environment', 'value' => 'prod'],
                                ['key' => 'nodepilot-slug', 'value' => 'discovered-upcloud'],
                            ],
                        ],
                    ],
                ], 200);
            }

            if ($request->method() === 'PUT' && $request->url() === 'https://api.upcloud.com/1.3/server/00c78863-db86-44ea-af70-d6edc4d162bf') {
                return Http::response([
                    'server' => [
                        'uuid' => '00c78863-db86-44ea-af70-d6edc4d162bf',
                        'title' => 'Discovered UpCloud',
                        'labels' => $request['server']['labels'] ?? ['label' => []],
                    ],
                ], 200);
            }

            return Http::response([], 404);
        });

        $this->signInToPanel($admin);

        Livewire::test(ListServers::class)
            ->call('addDiscoveredServer', (string) $discovered->getKey(), 'push')
            ->assertHasNoErrors();

        $server = Server::query()->where('provider_server_id', '00c78863-db86-44ea-af70-d6edc4d162bf')->firstOrFail();

        $this->assertSame('Discovered UpCloud', $server->name);
        $this->assertSame('discovered-upcloud', $server->slug);
        $this->assertSame('upcloud', $server->provisioning_source);
        $this->assertSame('push', $server->runtime_telemetry_transport);
        $this->assertNotNull($server->runtime_telemetry_token);
        $this->assertSame('root', $server->ssh_user);
        $this->assertSame('prod', $server->environment);
        $this->assertSame('nodepilot', $server->provider_metadata_json['nodepilot']['labels']['managed-by'] ?? null);

        $discovered->refresh();
        $this->assertSame('adopted', $discovered->resolution);
        $this->assertNotNull($discovered->resolved_at);

        $this->assertDatabaseHas('server_actions', [
            'server_id' => $server->getKey(),
            'user_id' => $admin->getKey(),
            'action_type' => 'server.adopt',
            'status' => ServerAction::STATUS_SUCCEEDED,
        ]);

        Queue::assertPushed(InstallRuntimeTelemetryAgentJob::class, function (InstallRuntimeTelemetryAgentJob $job) use ($server, $admin): bool {
            return $job->server->is($server)
                && $job->user?->is($admin)
                && $job->performPackageUpgrade === true;
        });
    }

    public function test_adoption_blocks_a_hetzner_server_that_is_already_linked_in_nodepilot(): void
    {
        $admin = User::factory()->admin()->create();
        $sshKey = SshKey::create([
            'name' => 'Hetzner adopt key',
            'slug' => 'hetzner-adopt-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:hetzner-adopt-key',
            'public_key' => 'ssh-ed25519 AAAAC3NzaHetznerAdopt adopt@example',
            'private_key_reference' => '/secure/keys/hetzner-adopt',
            'storage_driver' => 'system_path',
            'generated_by_system' => false,
            'is_active' => true,
        ]);

        Server::create([
            'name' => 'Linked Host',
            'slug' => 'linked-host',
            'provisioning_source' => 'hetzner_cloud',
            'provider_server_id' => '123456',
            'host' => '203.0.113.21',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'ssh_key_id' => $sshKey->getKey(),
            'environment' => 'prod',
            'has_docker' => false,
            'is_active' => true,
        ]);

        ProviderCredential::create([
            'name' => 'Hetzner Primary',
            'slug' => 'hetzner-primary',
            'provider_key' => 'hetzner_cloud',
            'credential_type' => 'api_token',
            'account_label' => 'Main account',
            'credentials_json' => ['token' => 'hcloud-secret-token'],
            'is_active' => true,
        ]);

        Http::fake([
            'https://api.hetzner.cloud/v1/servers*' => Http::response([
                'servers' => [
                    [
                        'id' => 123456,
                        'name' => 'existing-web-01',
                        'status' => 'running',
                        'server_type' => ['name' => 'cx22'],
                        'image' => ['name' => 'ubuntu-24.04'],
                        'public_net' => [
                            'ipv4' => ['ip' => '203.0.113.21'],
                        ],
                        'datacenter' => [
                            'location' => ['name' => 'fsn1'],
                        ],
                    ],
                ],
                'meta' => [
                    'pagination' => [
                        'next_page' => null,
                    ],
                ],
            ], 200),
        ]);

        $this->signInToPanel($admin);

        Livewire::test(AdoptHetznerServer::class)
            ->assertSee('Already linked to Linked Host.')
            ->set('selectedServerId', '123456')
            ->set('name', 'duplicate-link')
            ->set('inventorySlug', 'duplicate-link')
            ->set('environment', 'prod')
            ->set('sshKeyId', (string) $sshKey->getKey())
            ->set('sshUser', 'root')
            ->set('runtimeTelemetryTransport', 'ssh')
            ->call('adopt')
            ->assertHasErrors(['selectedServerId']);

        $this->assertSame(1, Server::query()->count());
    }

    public function test_existing_manual_server_with_matching_host_is_suggested_for_linking(): void
    {
        $admin = User::factory()->admin()->create();

        $manualServer = Server::create([
            'name' => 'Manual Existing Host',
            'slug' => 'manual-existing-host',
            'provisioning_source' => 'manual',
            'host' => '203.0.113.21',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'has_docker' => false,
            'is_active' => true,
            'runtime_telemetry_transport' => 'ssh',
        ]);

        ProviderCredential::create([
            'name' => 'Hetzner Primary',
            'slug' => 'hetzner-primary',
            'provider_key' => 'hetzner_cloud',
            'credential_type' => 'api_token',
            'account_label' => 'Main account',
            'credentials_json' => ['token' => 'hcloud-secret-token'],
            'is_active' => true,
        ]);

        Http::fake([
            'https://api.hetzner.cloud/v1/servers*' => Http::response([
                'servers' => [
                    [
                        'id' => 123456,
                        'name' => 'existing-web-01',
                        'status' => 'running',
                        'server_type' => ['name' => 'cx22'],
                        'image' => ['name' => 'ubuntu-24.04'],
                        'public_net' => [
                            'ipv4' => ['ip' => '203.0.113.21'],
                            'ipv6' => ['ip' => '2001:db8::21'],
                        ],
                        'datacenter' => [
                            'location' => ['name' => 'fsn1'],
                        ],
                    ],
                ],
                'meta' => [
                    'pagination' => [
                        'next_page' => null,
                    ],
                ],
            ], 200),
        ]);

        $this->signInToPanel($admin);

        Livewire::test(AdoptHetznerServer::class)
            ->call('selectExistingServer', '123456')
            ->call('selectInventoryMode', 'existing')
            ->assertSet('existingInventoryServerId', (string) $manualServer->getKey())
            ->assertSee('IP match');
    }

    public function test_admin_can_link_a_hetzner_server_to_an_existing_manual_nodepilot_server(): void
    {
        $admin = User::factory()->admin()->create();
        Queue::fake();

        $manualServer = Server::create([
            'name' => 'Manual Existing Host',
            'slug' => 'manual-existing-host',
            'provisioning_source' => 'manual',
            'host' => '203.0.113.21',
            'port' => 2222,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'environment' => 'lab',
            'has_docker' => true,
            'is_active' => true,
            'runtime_telemetry_transport' => 'push',
            'runtime_telemetry_token' => 'existing-token',
            'description' => 'Manual record before provider link',
        ]);

        ProviderCredential::create([
            'name' => 'Hetzner Primary',
            'slug' => 'hetzner-primary',
            'provider_key' => 'hetzner_cloud',
            'credential_type' => 'api_token',
            'account_label' => 'Main account',
            'credentials_json' => ['token' => 'hcloud-secret-token'],
            'is_active' => true,
        ]);

        Http::fake([
            'https://api.hetzner.cloud/v1/servers*' => function ($request) {
                if (str_contains($request->url(), '/servers/123456')) {
                    if ($request->method() === 'PUT') {
                        return Http::response([
                            'server' => [
                                'id' => 123456,
                                'name' => 'existing-web-01',
                                'status' => 'running',
                                'created' => '2026-04-08T10:30:00+00:00',
                                'labels' => $request['labels'],
                                'server_type' => ['name' => 'cx22'],
                                'image' => ['name' => 'ubuntu-24.04'],
                                'public_net' => [
                                    'ipv4' => ['ip' => '203.0.113.21'],
                                    'ipv6' => ['ip' => '2001:db8::21'],
                                ],
                                'private_net' => [
                                    ['ip' => '10.0.0.5'],
                                ],
                                'datacenter' => [
                                    'location' => ['name' => 'fsn1'],
                                ],
                            ],
                        ], 200);
                    }

                    return Http::response([
                        'server' => [
                            'id' => 123456,
                            'name' => 'existing-web-01',
                            'status' => 'running',
                            'created' => '2026-04-08T10:30:00+00:00',
                            'server_type' => ['name' => 'cx22'],
                            'image' => ['name' => 'ubuntu-24.04'],
                            'public_net' => [
                                'ipv4' => ['ip' => '203.0.113.21'],
                                'ipv6' => ['ip' => '2001:db8::21'],
                            ],
                            'private_net' => [
                                ['ip' => '10.0.0.5'],
                            ],
                            'datacenter' => [
                                'location' => ['name' => 'fsn1'],
                            ],
                        ],
                    ], 200);
                }

                return Http::response([
                    'servers' => [
                        [
                            'id' => 123456,
                            'name' => 'existing-web-01',
                            'status' => 'running',
                            'created' => '2026-04-08T10:30:00+00:00',
                            'server_type' => ['name' => 'cx22'],
                            'image' => ['name' => 'ubuntu-24.04'],
                            'public_net' => [
                                'ipv4' => ['ip' => '203.0.113.21'],
                                'ipv6' => ['ip' => '2001:db8::21'],
                            ],
                            'private_net' => [
                                ['ip' => '10.0.0.5'],
                            ],
                            'datacenter' => [
                                'location' => ['name' => 'fsn1'],
                            ],
                        ],
                    ],
                    'meta' => [
                        'pagination' => [
                            'next_page' => null,
                        ],
                    ],
                ], 200);
            },
        ]);

        $this->signInToPanel($admin);

        Livewire::test(AdoptHetznerServer::class)
            ->call('selectExistingServer', '123456')
            ->call('selectInventoryMode', 'existing')
            ->assertSet('existingInventoryServerId', (string) $manualServer->getKey())
            ->call('adopt')
            ->assertHasNoErrors();

        $manualServer->refresh();

        $this->assertSame('hetzner_cloud', $manualServer->provisioning_source);
        $this->assertSame('123456', $manualServer->provider_server_id);
        $this->assertSame('awaiting_ssh', $manualServer->provisioning_state);
        $this->assertSame('203.0.113.21', $manualServer->host);
        $this->assertSame(2222, $manualServer->port);
        $this->assertSame('nodepilot', $manualServer->ssh_user);
        $this->assertSame('push', $manualServer->runtime_telemetry_transport);
        $this->assertSame('existing-token', $manualServer->runtime_telemetry_token);
        $this->assertTrue($manualServer->has_docker);
        $this->assertSame('ubuntu-24.04', $manualServer->provider_metadata_json['image']['name'] ?? null);
        $this->assertSame('nodepilot', $manualServer->provider_metadata_json['labels']['managed-by'] ?? null);
        $this->assertSame('manual-existing-host', $manualServer->provider_metadata_json['labels']['nodepilot-slug'] ?? null);
        $this->assertSame('lab', $manualServer->provider_metadata_json['labels']['nodepilot-environment'] ?? null);

        $this->assertDatabaseHas('server_actions', [
            'server_id' => $manualServer->getKey(),
            'user_id' => $admin->getKey(),
            'action_type' => 'server.adopt',
            'status' => ServerAction::STATUS_SUCCEEDED,
        ]);

        Queue::assertNotPushed(InstallRuntimeTelemetryAgentJob::class);

        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/servers/123456')
            && $request->method() === 'PUT'
            && $request['labels'] === [
                'managed-by' => 'nodepilot',
                'nodepilot-slug' => 'manual-existing-host',
                'nodepilot-environment' => 'lab',
            ]);
    }

    public function test_provision_is_blocked_when_fresh_availability_no_longer_allows_the_selected_server_type(): void
    {
        $admin = User::factory()->admin()->create();
        $sshKey = SshKey::create([
            'name' => 'Hetzner bootstrap key',
            'slug' => 'hetzner-bootstrap-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:hetzner-bootstrap-key',
            'public_key' => 'ssh-ed25519 AAAAC3NzaHetznerBootstrap bootstrap@example',
            'private_key_reference' => '/secure/keys/hetzner-bootstrap',
            'storage_driver' => 'system_path',
            'generated_by_system' => false,
            'is_active' => true,
        ]);

        $catalog = \Mockery::mock(HetznerCloudCatalogService::class);
        $catalog->shouldReceive('serverTypes')->andReturn([
            [
                'name' => 'cx22',
                'description' => 'CX 22',
                'cpu_type' => 'shared',
                'category' => 'regular_purpose',
                'architecture' => 'x86',
                'prices' => [
                    ['location' => 'fsn1', 'included_traffic' => 1, 'price_hourly' => ['gross' => '0.01'], 'price_monthly' => ['gross' => '7.49']],
                ],
            ],
        ]);
        $catalog->shouldReceive('refreshServerTypes')->andReturn([]);
        $catalog->shouldReceive('systemImages')->andReturn([
            [
                'name' => 'ubuntu-24.04',
                'description' => 'Ubuntu 24.04',
                'os_flavor' => 'ubuntu',
                'os_version' => '24.04',
                'architecture' => 'x86',
                'deprecated' => false,
            ],
        ]);
        $catalog->shouldReceive('appImages')->andReturn([]);
        $catalog->shouldReceive('networks')->andReturn([]);
        $catalog->shouldReceive('serverTypeRow')->andReturn([
            'name' => 'CX22',
            'code' => 'cx22',
            'cpu_type' => 'shared',
            'cpu_type_label' => 'Shared resources',
            'category' => 'regular_purpose',
            'category_label' => 'Regular performance',
            'architecture' => 'x86',
            'architecture_label' => 'x86',
            'cores' => 2,
            'memory_gb' => 4.0,
            'disk_gb' => 40,
            'traffic_tb' => 20.0,
            'price_hourly_gross' => 0.01,
            'price_monthly_gross' => 7.49,
            'price_location' => 'FSN1',
        ]);
        $catalog->shouldReceive('serverTypeDetails')->andReturn('CX22 (CX 22)');
        $this->app->instance(HetznerCloudCatalogService::class, $catalog);

        $project = \Mockery::mock(HetznerCloudProjectService::class);
        $project->shouldNotReceive('ensureSshKeyExists');
        $this->app->instance(HetznerCloudProjectService::class, $project);

        $this->signInToPanel($admin);

        Livewire::test(ProvisionHetznerServer::class)
            ->set('name', 'np-stale-01')
            ->set('inventorySlug', 'np-stale-01')
            ->set('environment', 'prod')
            ->set('sshKeyId', (string) $sshKey->getKey())
            ->set('serverType', 'cx22')
            ->set('image', 'ubuntu-24.04')
            ->set('location', 'fsn1')
            ->set('sshUser', 'root')
            ->set('runtimeTelemetryTransport', 'ssh')
            ->call('provision')
            ->assertHasErrors(['serverType']);

        $this->assertDatabaseMissing('servers', [
            'slug' => 'np-stale-01',
        ]);

        Http::assertNothingSent();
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
                'private_key_reference' => '/srv/nodepilot/managed-ssh-keys/inline-key',
                'storage_driver' => 'system_path',
                'generated_by_system' => true,
            ]);

        $this->app->instance(SshKeyProvisioner::class, $provisioner);

        $this->signInToPanel($admin);

        Livewire::test(CreateServer::class)
            ->mountAction([
                [
                    'name' => 'createSshKey',
                    'context' => [
                        'schemaComponent' => 'form.ssh_key_id',
                    ],
                ],
            ])
            ->fillForm([
                'name' => 'Inline key',
                'algorithm' => 'ed25519',
                'is_active' => true,
            ])
            ->assertSchemaStateSet([
                'slug' => 'inline-key',
            ])
            ->callMountedAction()
            ->assertSet('data.ssh_key_id', SshKey::query()->value('id'));

        $sshKey = SshKey::query()->firstOrFail();

        $this->assertSame('Inline key', $sshKey->name);
        $this->assertSame('SHA256:inline-key', $sshKey->fingerprint);
        $this->assertSame('/srv/nodepilot/managed-ssh-keys/inline-key', $sshKey->private_key_reference);
        $this->assertTrue($sshKey->generated_by_system);
    }

    public function test_admin_can_generate_an_ssh_key_inline_from_the_hetzner_provisioning_page(): void
    {
        $admin = User::factory()->admin()->create();

        $catalog = \Mockery::mock(HetznerCloudCatalogService::class);
        $catalog->shouldReceive('serverTypes')->andReturn([]);
        $catalog->shouldReceive('systemImages')->andReturn([]);
        $catalog->shouldReceive('appImages')->andReturn([]);
        $catalog->shouldReceive('networks')->andReturn([]);
        $catalog->shouldReceive('serverTypeDetails')->andReturn('Choose a server type to see CPU, memory, storage, traffic, and pricing details.');
        $this->app->instance(HetznerCloudCatalogService::class, $catalog);

        $provisioner = \Mockery::mock(SshKeyProvisioner::class);
        $provisioner->shouldReceive('generate')
            ->once()
            ->with('inline-provision-key', 'ed25519')
            ->andReturn([
                'fingerprint' => 'SHA256:inline-provision-key',
                'public_key' => 'ssh-ed25519 AAAAC3NzaProvision inline@example',
                'private_key_reference' => '/srv/nodepilot/managed-ssh-keys/inline-provision-key',
                'storage_driver' => 'system_path',
                'generated_by_system' => true,
            ]);

        $this->app->instance(SshKeyProvisioner::class, $provisioner);

        $this->signInToPanel($admin);

        Livewire::test(ProvisionHetznerServer::class)
            ->mountAction([
                [
                    'name' => 'createSshKey',
                    'context' => [
                        'schemaComponent' => 'form.sshKeyId',
                    ],
                ],
            ])
            ->fillForm([
                'name' => 'Inline provision key',
                'algorithm' => 'ed25519',
                'is_active' => true,
            ])
            ->assertSchemaStateSet([
                'slug' => 'inline-provision-key',
            ])
            ->callMountedAction()
            ->assertSet('sshKeyId', (string) SshKey::query()->value('id'));

        $sshKey = SshKey::query()->firstOrFail();

        $this->assertSame('Inline provision key', $sshKey->name);
        $this->assertSame('SHA256:inline-provision-key', $sshKey->fingerprint);
        $this->assertSame('/srv/nodepilot/managed-ssh-keys/inline-provision-key', $sshKey->private_key_reference);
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
                'provisioning_source' => 'hetzner_cloud',
                'provider_server_id' => 'srv-updated-01',
                'provisioning_state' => 'managed',
                'provider_metadata_json' => json_encode(['region' => 'nbg1', 'server_type' => 'cx32']),
                'host' => 'updated.example.internal',
                'port' => 2200,
                'connection_type' => 'ssh',
                'ssh_user' => 'ops',
                'runtime_telemetry_transport' => 'push',
                'runtime_telemetry_token' => 'updated-agent-token',
                'ssh_key_id' => $updatedSshKey->id,
                'environment' => 'lab',
                'provisioned_at' => '2026-04-06T11:00',
                'managed_at' => '2026-04-06T11:20',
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
        $this->assertSame('hetzner_cloud', $server->provisioning_source);
        $this->assertSame('srv-updated-01', $server->provider_server_id);
        $this->assertSame('managed', $server->provisioning_state);
        $this->assertSame(['region' => 'nbg1', 'server_type' => 'cx32'], $server->provider_metadata_json);
        $this->assertSame('lab', $server->environment);
        $this->assertTrue($server->has_docker);
        $this->assertFalse($server->is_active);
        $this->assertSame('2026-04-06 11:00:00', $server->provisioned_at?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-04-06 11:20:00', $server->managed_at?->format('Y-m-d H:i:s'));
        $this->assertSame(['ops', 'lab'], $server->tags);
        $this->assertSame($updatedSshKey->id, $server->ssh_key_id);
        $this->assertSame('push', $server->runtime_telemetry_transport);
        $this->assertSame('updated-agent-token', $server->runtime_telemetry_token);
    }

    public function test_view_page_shows_latest_status_snapshot_details(): void
    {
        Carbon::setTestNow('2026-04-06 12:00:00');

        $viewer = User::factory()->viewer()->create();
        $server = Server::create([
            'name' => 'Status Host',
            'slug' => 'status-host',
            'host' => 'status.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'environment' => 'lab',
            'has_docker' => true,
            'is_active' => true,
            'tags' => ['docker', 'lab'],
        ]);

        ServerStatus::create([
            'server_id' => $server->id,
            'os_name' => 'Debian GNU/Linux 12 (bookworm)',
            'os_version' => '12',
            'kernel_version' => '6.1.0-21-amd64',
            'uptime_seconds' => 7200,
            'cpu_load_1' => 0.15,
            'cpu_load_5' => 0.22,
            'cpu_load_15' => 0.31,
            'memory_total_mb' => 16000,
            'memory_used_mb' => 2400,
            'disk_total_kb' => 50000000,
            'disk_used_kb' => 12500000,
            'filesystem' => '/dev/vda1',
            'mount_point' => '/',
            'docker_version' => '28.0.4',
            'docker_compose_version' => '2.35.1',
            'collected_at' => now()->subMinutes(5),
        ]);

        $server->forceFill([
            'last_status' => 'online',
            'last_seen_at' => now(),
        ])->save();

        $this->signInToPanel($viewer);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertSee('Inventory')
            ->assertSee('Latest Status')
            ->assertSeeHtml('wire:poll.visible.2s="refreshLiveData"')
            ->assertSee('Runtime Metadata')
            ->assertSee('Docker Containers')
            ->assertSee('Fresh')
            ->assertSee('Docker detected')
            ->assertSee('Online')
            ->assertSee('2026-04-06 12:00:00')
            ->assertSee('Debian GNU/Linux 12 (bookworm)')
            ->assertSee('6.1.0-21-amd64')
            ->assertSee('28.0.4')
            ->assertSee('2.35.1')
            ->assertSee('0.15 / 0.22 / 0.31')
            ->assertSee('2400 / 16000 MB')
            ->assertSee('/: 25.0% used');
    }

    public function test_view_page_surfaces_refresh_lifecycle_reasons(): void
    {
        $viewer = User::factory()->viewer()->create();
        $server = $this->createServerWithManagedSshKey('refresh-lifecycle-host');

        $server->forceFill([
            'status_refresh_state' => RefreshJobLifecycleManager::STATE_PAUSED,
            'status_refresh_failures' => 2,
            'status_refresh_paused_until' => Carbon::parse('2026-04-06 12:30:00', 'UTC'),
            'status_refresh_last_failure_at' => Carbon::parse('2026-04-06 12:00:00', 'UTC'),
            'status_refresh_last_error' => 'Status probe exhausted SSH retries.',
            'runtime_refresh_state' => RefreshJobLifecycleManager::STATE_STOPPED,
            'runtime_refresh_failures' => 4,
            'runtime_refresh_last_failure_at' => Carbon::parse('2026-04-06 11:45:00', 'UTC'),
            'runtime_refresh_last_error' => 'Runtime telemetry refresh failed permanently.',
            'runtime_telemetry_transport' => 'ssh',
        ])->save();

        $this->signInToPanel($viewer);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertSee('Status refresh lifecycle')
            ->assertSee('Paused')
            ->assertSee('Status refresh failures')
            ->assertSee('2')
            ->assertSee('Status probe exhausted SSH retries.')
            ->assertSee('Runtime refresh lifecycle')
            ->assertSee('Stopped')
            ->assertSee('Runtime refresh failures')
            ->assertSee('4')
            ->assertSee('Runtime telemetry refresh failed permanently.');
    }

    public function test_admin_can_reset_ssh_refresh_lifecycle_from_the_view_page(): void
    {
        $admin = User::factory()->admin()->create();
        $server = $this->createServerWithManagedSshKey('refresh-reset-host');

        $server->forceFill([
            'status_refresh_state' => RefreshJobLifecycleManager::STATE_STOPPED,
            'status_refresh_failures' => 4,
            'status_refresh_paused_until' => Carbon::parse('2026-04-06 12:30:00', 'UTC'),
            'status_refresh_last_failure_at' => Carbon::parse('2026-04-06 12:00:00', 'UTC'),
            'status_refresh_last_error' => 'Status refresh stopped after repeated failures.',
            'runtime_refresh_state' => RefreshJobLifecycleManager::STATE_PAUSED,
            'runtime_refresh_failures' => 2,
            'runtime_refresh_paused_until' => Carbon::parse('2026-04-06 12:30:00', 'UTC'),
            'runtime_refresh_last_failure_at' => Carbon::parse('2026-04-06 12:00:00', 'UTC'),
            'runtime_refresh_last_error' => 'Runtime refresh paused after repeated failures.',
            'runtime_telemetry_transport' => 'ssh',
        ])->save();

        $this->signInToPanel($admin);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertActionExists('resetSshRefreshLifecycle')
            ->callAction('resetSshRefreshLifecycle');

        $server->refresh();

        $this->assertSame(RefreshJobLifecycleManager::STATE_ACTIVE, $server->status_refresh_state);
        $this->assertSame(0, $server->status_refresh_failures);
        $this->assertNull($server->status_refresh_paused_until);
        $this->assertNull($server->status_refresh_last_failure_at);
        $this->assertNull($server->status_refresh_last_error);
        $this->assertSame(RefreshJobLifecycleManager::STATE_ACTIVE, $server->runtime_refresh_state);
        $this->assertSame(0, $server->runtime_refresh_failures);
        $this->assertNull($server->runtime_refresh_paused_until);
        $this->assertNull($server->runtime_refresh_last_failure_at);
        $this->assertNull($server->runtime_refresh_last_error);
    }

    public function test_view_page_surfaces_key_provider_metadata_for_hetzner_servers(): void
    {
        $viewer = User::factory()->viewer()->create();
        $server = Server::create([
            'name' => 'Provider Metadata Host',
            'slug' => 'provider-metadata-host',
            'host' => '203.0.113.21',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'provisioning_source' => 'hetzner_cloud',
            'provider_server_id' => '123456',
            'provider_metadata_refreshed_at' => '2026-04-10 08:15:00',
            'provider_metadata_json' => [
                'status' => 'running',
                'labels' => [
                    'managed-by' => 'nodepilot',
                    'nodepilot-slug' => 'provider-metadata-host',
                    'nodepilot-environment' => 'prod',
                ],
                'server_type' => [
                    'name' => 'cx22',
                ],
                'image' => [
                    'name' => 'ubuntu-24.04',
                    'description' => 'Ubuntu 24.04',
                ],
                'public_net' => [
                    'ipv4' => ['ip' => '203.0.113.21'],
                    'ipv6' => ['ip' => '2001:db8::21'],
                ],
                'datacenter' => [
                    'location' => [
                        'name' => 'fsn1',
                    ],
                ],
            ],
            'has_docker' => false,
            'is_active' => true,
        ]);

        $this->signInToPanel($viewer);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertSee('Falkenstein, Germany (FSN1)')
            ->assertSee('Running')
            ->assertSee('This is the last provider lifecycle state saved in provider metadata.')
            ->assertSee('2026-04-10 08:15:00')
            ->assertSee('CX22')
            ->assertSee('Ubuntu 24.04')
            ->assertSee('203.0.113.21')
            ->assertSee('2001:db8::21')
            ->assertSee('managed-by=nodepilot')
            ->assertSee('nodepilot-environment=prod')
            ->assertSee('nodepilot-slug=provider-metadata-host');
    }

    public function test_view_page_surfaces_key_provider_metadata_for_upcloud_servers_with_raw_provider_payloads(): void
    {
        $viewer = User::factory()->viewer()->create();
        $server = Server::create([
            'name' => 'UpCloud Metadata Host',
            'slug' => 'upcloud-metadata-host',
            'host' => '198.51.100.31',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'provisioning_source' => 'upcloud',
            'provider_server_id' => '00c78863-db86-44ea-af70-d6edc4d162bf',
            'provider_metadata_refreshed_at' => '2026-04-10 08:15:00',
            'provider_metadata_json' => [
                'state' => 'started',
                'zone' => 'se-sto1',
                'plan' => 'DEV-1xCPU-1GB-10GB',
                'labels' => [
                    'label' => [
                        ['key' => 'managed-by', 'value' => 'nodepilot'],
                        ['key' => 'nodepilot-slug', 'value' => 'upcloud-metadata-host'],
                        ['key' => 'nodepilot-environment', 'value' => 'prod'],
                    ],
                ],
                'ip_addresses' => [
                    'ip_address' => [
                        ['access' => 'public', 'address' => '198.51.100.31', 'family' => 'IPv4'],
                        ['access' => 'public', 'address' => '2001:db8::31', 'family' => 'IPv6'],
                    ],
                ],
            ],
            'has_docker' => false,
            'is_active' => true,
        ]);

        $this->signInToPanel($viewer);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertSee('Stockholm, Sweden (SE-STO1)')
            ->assertSee('Started')
            ->assertSee('2026-04-10 08:15:00')
            ->assertSee('DEV-1XCPU-1GB-10GB')
            ->assertSee('198.51.100.31')
            ->assertSee('2001:db8::31')
            ->assertSee('managed-by=nodepilot')
            ->assertSee('nodepilot-environment=prod')
            ->assertSee('nodepilot-slug=upcloud-metadata-host');
    }

    public function test_view_page_hides_runtime_and_latest_status_sections_for_provider_deleted_servers(): void
    {
        $viewer = User::factory()->viewer()->create();
        $server = Server::create([
            'name' => 'Deleted Provider View Host',
            'slug' => 'deleted-provider-view-host',
            'host' => '203.0.113.200',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'provisioning_source' => 'hetzner_cloud',
            'provider_server_id' => '123456',
            'provisioning_state' => 'deleted',
            'runtime_telemetry_transport' => 'ssh',
            'has_docker' => false,
            'is_active' => false,
        ]);

        $this->signInToPanel($viewer);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertSee('Inventory')
            ->assertSee('Deleted at Provider')
            ->assertSee('This server no longer exists at the provider.')
            ->assertDontSee('Latest Status')
            ->assertDontSee('Runtime Metadata')
            ->assertDontSee('Provider status')
            ->assertDontSee('Provider metadata refreshed')
            ->assertDontSee('Observed status')
            ->assertDontSee('Install Push Agent')
            ->assertSee('Action History');
    }

    public function test_admin_can_refresh_provider_metadata_from_the_view_page(): void
    {
        $admin = User::factory()->admin()->create();

        $server = Server::create([
            'name' => 'Refreshable Provider Host',
            'slug' => 'refreshable-provider-host',
            'host' => '203.0.113.80',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'provisioning_source' => 'hetzner_cloud',
            'provider_server_id' => '123456',
            'provider_metadata_json' => ['status' => 'off'],
            'has_docker' => false,
            'is_active' => true,
        ]);

        $service = \Mockery::mock(RefreshProviderMetadataService::class);
        $service->shouldReceive('refresh')
            ->once()
            ->withArgs(fn (Server $record): bool => $record->is($server))
            ->andReturnUsing(function (Server $record): array {
                $record->forceFill([
                    'provider_metadata_json' => ['status' => 'running'],
                    'provider_metadata_refreshed_at' => '2026-04-10 09:30:00',
                ])->save();

                return $record->provider_metadata_json;
            });
        $this->app->instance(RefreshProviderMetadataService::class, $service);

        $this->signInToPanel($admin);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertActionExists('refreshProviderMetadata')
            ->callAction('refreshProviderMetadata')
            ->assertSee('Running')
            ->assertSee('2026-04-10 09:30:00');

        $this->assertDatabaseHas('servers', [
            'id' => $server->getKey(),
            'provider_metadata_refreshed_at' => '2026-04-10 09:30:00',
        ]);
    }

    public function test_provider_power_actions_are_visible_only_for_supported_provider_states(): void
    {
        $admin = User::factory()->admin()->create();

        $runningHetzner = $this->createProviderBackedServerWithManagedSshKey('provider-power-running-hetzner', 'hetzner_cloud', '101');
        $runningHetzner->forceFill([
            'provider_metadata_json' => ['status' => 'running'],
            'provisioning_state' => 'managed',
        ])->save();

        $stoppedUpcloud = $this->createProviderBackedServerWithManagedSshKey('provider-power-stopped-upcloud', 'upcloud', '102');
        $stoppedUpcloud->forceFill([
            'provider_metadata_json' => ['state' => 'stopped'],
            'provisioning_state' => 'managed',
        ])->save();

        $maintenanceUpcloud = $this->createProviderBackedServerWithManagedSshKey('provider-power-maintenance-upcloud', 'upcloud', '103');
        $maintenanceUpcloud->forceFill([
            'provider_metadata_json' => ['state' => 'maintenance'],
            'provisioning_state' => 'managed',
        ])->save();

        $deletedHetzner = $this->createProviderBackedServerWithManagedSshKey('provider-power-deleted-hetzner', 'hetzner_cloud', '104');
        $deletedHetzner->forceFill([
            'provider_metadata_json' => ['status' => 'running'],
            'provisioning_state' => 'deleted',
        ])->save();

        $manualServer = $this->createServerWithManagedSshKey('provider-power-manual');

        $manager = \Mockery::mock(ProviderProjectManager::class);
        $manager->shouldReceive('supports')->andReturnTrue();
        $this->app->instance(ProviderProjectManager::class, $manager);

        $this->signInToPanel($admin);

        Livewire::test(ListServers::class)
            ->assertActionHidden([
                ['name' => 'startProviderServer', 'context' => ['table' => true, 'recordKey' => $runningHetzner]],
            ])
            ->assertActionVisible([
                ['name' => 'stopProviderServer', 'context' => ['table' => true, 'recordKey' => $runningHetzner]],
            ])
            ->assertActionVisible([
                ['name' => 'restartProviderServer', 'context' => ['table' => true, 'recordKey' => $runningHetzner]],
            ])
            ->assertActionVisible([
                ['name' => 'startProviderServer', 'context' => ['table' => true, 'recordKey' => $stoppedUpcloud]],
            ])
            ->assertActionHidden([
                ['name' => 'stopProviderServer', 'context' => ['table' => true, 'recordKey' => $stoppedUpcloud]],
            ])
            ->assertActionHidden([
                ['name' => 'restartProviderServer', 'context' => ['table' => true, 'recordKey' => $stoppedUpcloud]],
            ])
            ->assertActionHidden([
                ['name' => 'startProviderServer', 'context' => ['table' => true, 'recordKey' => $maintenanceUpcloud]],
            ])
            ->assertActionHidden([
                ['name' => 'stopProviderServer', 'context' => ['table' => true, 'recordKey' => $maintenanceUpcloud]],
            ])
            ->assertActionHidden([
                ['name' => 'restartProviderServer', 'context' => ['table' => true, 'recordKey' => $deletedHetzner]],
            ])
            ->assertActionHidden([
                ['name' => 'startProviderServer', 'context' => ['table' => true, 'recordKey' => $manualServer]],
            ]);

        Livewire::test(ViewServer::class, ['record' => $runningHetzner->getKey()])
            ->assertActionHidden('startProviderServer')
            ->assertActionExists('stopProviderServer')
            ->assertActionExists('restartProviderServer');

        Livewire::test(ViewServer::class, ['record' => $stoppedUpcloud->getKey()])
            ->assertActionExists('startProviderServer')
            ->assertActionHidden('stopProviderServer')
            ->assertActionHidden('restartProviderServer');
    }

    public function test_admin_can_request_provider_start_from_the_list_page(): void
    {
        $admin = User::factory()->admin()->create();
        $server = $this->createProviderBackedServerWithManagedSshKey('provider-power-table-start', 'upcloud', 'up-start-101');
        $server->forceFill([
            'provider_metadata_json' => ['state' => 'stopped'],
            'provisioning_state' => 'managed',
        ])->save();

        $manager = \Mockery::mock(ProviderProjectManager::class);
        $manager->shouldReceive('supports')->andReturnTrue();
        $manager->shouldReceive('startServer')
            ->once()
            ->with('upcloud', 'up-start-101');
        $this->app->instance(ProviderProjectManager::class, $manager);

        $this->signInToPanel($admin);

        Livewire::test(ListServers::class)
            ->assertActionVisible([
                ['name' => 'startProviderServer', 'context' => ['table' => true, 'recordKey' => $server]],
            ])
            ->callAction([
                ['name' => 'startProviderServer', 'context' => ['table' => true, 'recordKey' => $server]],
            ]);

        $action = ServerAction::query()
            ->whereBelongsTo($server)
            ->where('action_type', 'server.power.start')
            ->latest('id')
            ->first();

        $this->assertInstanceOf(ServerAction::class, $action);
        $this->assertSame(ServerAction::STATUS_SUCCEEDED, $action->status);
        $this->assertSame($admin->id, $action->user_id);
        $this->assertStringContainsString('Requested start', (string) $action->output_text);
    }

    public function test_admin_can_request_provider_restart_from_the_view_page(): void
    {
        $admin = User::factory()->admin()->create();
        $server = $this->createProviderBackedServerWithManagedSshKey('provider-power-view-restart', 'hetzner_cloud', 'restart-101');
        $server->forceFill([
            'provider_metadata_json' => ['status' => 'running'],
            'provisioning_state' => 'managed',
        ])->save();

        $manager = \Mockery::mock(ProviderProjectManager::class);
        $manager->shouldReceive('supports')->andReturnTrue();
        $manager->shouldReceive('restartServer')
            ->once()
            ->with('hetzner_cloud', 'restart-101');
        $this->app->instance(ProviderProjectManager::class, $manager);

        $this->signInToPanel($admin);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertActionHidden('startProviderServer')
            ->assertActionExists('restartProviderServer')
            ->callAction('restartProviderServer');

        $action = ServerAction::query()
            ->whereBelongsTo($server)
            ->where('action_type', 'server.power.restart')
            ->latest('id')
            ->first();

        $this->assertInstanceOf(ServerAction::class, $action);
        $this->assertSame(ServerAction::STATUS_SUCCEEDED, $action->status);
        $this->assertSame($admin->id, $action->user_id);
        $this->assertStringContainsString('Requested restart', (string) $action->output_text);
    }

    public function test_failed_provider_power_requests_are_logged_on_the_view_page(): void
    {
        $admin = User::factory()->admin()->create();
        $server = $this->createProviderBackedServerWithManagedSshKey('provider-power-view-stop-failure', 'upcloud', 'stop-101');
        $server->forceFill([
            'provider_metadata_json' => ['state' => 'started'],
            'provisioning_state' => 'managed',
        ])->save();

        $manager = \Mockery::mock(ProviderProjectManager::class);
        $manager->shouldReceive('supports')->andReturnTrue();
        $manager->shouldReceive('stopServer')
            ->once()
            ->with('upcloud', 'stop-101')
            ->andThrow(new ProvisioningException('UpCloud server stop failed.'));
        $this->app->instance(ProviderProjectManager::class, $manager);

        $this->signInToPanel($admin);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertActionExists('stopProviderServer')
            ->callAction('stopProviderServer');

        $action = ServerAction::query()
            ->whereBelongsTo($server)
            ->where('action_type', 'server.power.stop')
            ->latest('id')
            ->first();

        $this->assertInstanceOf(ServerAction::class, $action);
        $this->assertSame(ServerAction::STATUS_FAILED, $action->status);
        $this->assertSame($admin->id, $action->user_id);
        $this->assertSame('UpCloud server stop failed.', $action->error_text);
        $this->assertDatabaseHas('servers', [
            'id' => $server->getKey(),
        ]);
    }

    public function test_view_page_formats_display_times_using_the_configured_app_timezone(): void
    {
        config()->set('app.timezone', 'Europe/Stockholm');

        $viewer = User::factory()->viewer()->create();
        $server = $this->createServerWithManagedSshKey('timezone-display-host');

        ServerStatus::create([
            'server_id' => $server->id,
            'os_name' => 'Debian GNU/Linux 12 (bookworm)',
            'os_version' => '12',
            'kernel_version' => '6.1.0-21-amd64',
            'uptime_seconds' => 7200,
            'cpu_load_1' => 0.15,
            'cpu_load_5' => 0.22,
            'cpu_load_15' => 0.31,
            'memory_total_mb' => 16000,
            'memory_used_mb' => 2400,
            'disk_total_kb' => 50000000,
            'disk_used_kb' => 12500000,
            'filesystem' => '/dev/vda1',
            'mount_point' => '/',
            'docker_version' => '28.0.4',
            'docker_compose_version' => '2.35.1',
            'collected_at' => Carbon::parse('2026-04-06 12:00:00', 'UTC'),
        ]);

        $server->forceFill([
            'last_status' => 'online',
            'last_seen_at' => Carbon::parse('2026-04-06 12:00:00', 'UTC'),
        ])->save();

        ServerAction::create([
            'server_id' => $server->id,
            'user_id' => null,
            'action_type' => 'server.refresh_status',
            'target_type' => 'server',
            'target_name' => $server->name,
            'status' => ServerAction::STATUS_SUCCEEDED,
            'started_at' => Carbon::parse('2026-04-06 12:00:00', 'UTC'),
            'finished_at' => Carbon::parse('2026-04-06 12:00:02', 'UTC'),
        ]);

        $this->signInToPanel($viewer);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertSee('2026-04-06 14:00:00');
    }

    public function test_view_page_live_refresh_updates_runtime_snapshot_without_full_page_reload(): void
    {
        Carbon::setTestNow('2026-04-06 12:00:00');

        $viewer = User::factory()->viewer()->create();
        $server = $this->createServerWithManagedSshKey('live-refresh-host');

        ServerStatus::create([
            'server_id' => $server->id,
            'os_name' => 'Debian GNU/Linux 12 (bookworm)',
            'os_version' => '12',
            'kernel_version' => '6.1.0-21-amd64',
            'uptime_seconds' => 7200,
            'cpu_load_1' => 0.15,
            'cpu_load_5' => 0.22,
            'cpu_load_15' => 0.31,
            'memory_total_mb' => 16000,
            'memory_used_mb' => 2400,
            'disk_total_kb' => 50000000,
            'disk_used_kb' => 12500000,
            'filesystem' => '/dev/vda1',
            'mount_point' => '/',
            'docker_version' => '28.0.4',
            'docker_compose_version' => '2.35.1',
            'collected_at' => now()->subMinute(),
        ]);

        $server->forceFill([
            'has_docker' => true,
            'last_status' => 'online',
            'last_seen_at' => now()->subMinute(),
        ])->save();

        $this->signInToPanel($viewer);

        $component = Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertSee('0.15 / 0.22 / 0.31')
            ->assertSee('2400 / 16000 MB')
            ->assertSee('2026-04-06 11:59:00');

        Carbon::setTestNow('2026-04-06 12:01:30');

        ServerStatus::create([
            'server_id' => $server->id,
            'os_name' => 'Debian GNU/Linux 12 (bookworm)',
            'os_version' => '12',
            'kernel_version' => '6.1.0-21-amd64',
            'uptime_seconds' => 7290,
            'cpu_load_1' => 0.55,
            'cpu_load_5' => 0.44,
            'cpu_load_15' => 0.39,
            'memory_total_mb' => 16000,
            'memory_used_mb' => 3100,
            'disk_total_kb' => 50000000,
            'disk_used_kb' => 13000000,
            'filesystem' => '/dev/vda1',
            'mount_point' => '/',
            'docker_version' => '28.0.4',
            'docker_compose_version' => '2.35.1',
            'collected_at' => now(),
        ]);

        $server->forceFill([
            'last_status' => 'online',
            'last_seen_at' => now(),
        ])->save();

        $component
            ->call('refreshLiveData')
            ->assertSee('0.55 / 0.44 / 0.39')
            ->assertSee('3100 / 16000 MB')
            ->assertSee('2026-04-06 12:01:30');
    }

    public function test_admin_view_page_shows_runtime_telemetry_install_command_for_push_servers(): void
    {
        $admin = User::factory()->admin()->create();
        $server = $this->createServerWithManagedSshKey('push-install-host');
        $server->forceFill([
            'runtime_telemetry_transport' => 'push',
            'runtime_telemetry_token' => 'push-secret-token',
        ])->save();

        config()->set('nodepilot.runtime_telemetry.public_base_url', 'https://rogasp.ngrok.dev');

        $this->signInToPanel($admin);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertSee('Install Push Agent')
            ->assertActionExists('installPushAgent')
            ->assertSee('Copy repo install command')
            ->assertSee('https://rogasp.ngrok.dev')
            ->assertSee('sudo ./scripts/runtime-telemetry-agent/install.sh')
            ->assertSee('Install Over SSH From The UI')
            ->assertSee('upload the bundled files')
            ->assertSee('--server-slug')
            ->assertSee('push-install-host')
            ->assertSee('--token')
            ->assertSee('push-secret-token')
            ->assertSee('/etc/nodepilot/runtime-telemetry-agent.env');
    }

    public function test_viewer_does_not_see_runtime_telemetry_install_command(): void
    {
        $viewer = User::factory()->viewer()->create();
        $server = $this->createServerWithManagedSshKey('push-install-viewer-host');
        $server->forceFill([
            'runtime_telemetry_transport' => 'push',
            'runtime_telemetry_token' => 'viewer-hidden-token',
        ])->save();

        config()->set('nodepilot.runtime_telemetry.public_base_url', 'https://rogasp.ngrok.dev');

        $this->signInToPanel($viewer);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertDontSee('Install Push Agent')
            ->assertDontSee('viewer-hidden-token')
            ->assertDontSee('Copy repo install command');
    }

    public function test_admin_can_install_the_runtime_telemetry_push_agent_from_the_view_page(): void
    {
        $admin = User::factory()->admin()->create();
        $server = $this->createServerWithManagedSshKey('push-install-action-host');
        $server->forceFill([
            'runtime_telemetry_transport' => 'push',
            'runtime_telemetry_token' => 'push-install-token',
            'ssh_user' => 'root',
        ])->save();

        $service = \Mockery::mock(InstallRuntimeTelemetryAgentService::class);
        $service->shouldReceive('execute')
            ->once()
            ->withArgs(fn (Server $passedServer, ?User $passedUser, int $intervalSeconds = 60): bool => $passedServer->is($server) && $passedUser?->is($admin) && $intervalSeconds === 60)
            ->andReturn(new SshExecutionResult(0, 'Installed Nodepilot runtime telemetry agent.', ''));
        $this->app->instance(InstallRuntimeTelemetryAgentService::class, $service);

        config()->set('nodepilot.runtime_telemetry.public_base_url', 'https://rogasp.ngrok.dev');

        $this->signInToPanel($admin);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertActionExists('installPushAgent')
            ->callAction('installPushAgent');
    }

    public function test_edit_page_does_not_use_runtime_metadata_as_primary_context(): void
    {
        $admin = User::factory()->admin()->create();
        $server = $this->createServerWithManagedSshKey('edit-runtime-host');
        $server->forceFill([
            'has_docker' => true,
            'last_status' => 'online',
            'last_seen_at' => Carbon::parse('2026-04-06 12:00:00'),
        ])->save();

        $this->signInToPanel($admin);

        Livewire::test(EditServer::class, ['record' => $server->getKey()])
            ->assertDontSee('Runtime metadata')
            ->assertDontSee('Docker capability')
            ->assertDontSee('Observed status')
            ->assertDontSee('Observed last seen');
    }

    public function test_admin_can_run_test_connection_from_the_view_page(): void
    {
        Carbon::setTestNow('2026-04-06 12:00:00');

        $admin = User::factory()->admin()->create();
        $server = $this->createServerWithManagedSshKey('refresh-host');

        $this->app->instance(
            SshCommandRunner::class,
            new ServerResourceFakeRunner([
                ReadOnlyServerStatusCommand::class => new SshExecutionResult(0, $this->sampleProbeOutput(), ''),
                ReadOnlyDockerContainerSnapshotCommand::class => new SshExecutionResult(0, $this->sampleDockerSnapshotOutput(), ''),
            ]),
        );

        $this->signInToPanel($admin);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertActionExists('runTestConnection')
            ->callAction('runTestConnection');

        $server->refresh();

        $this->assertSame('online', $server->last_status);
        $this->assertSame('2026-04-06 12:00:00', $server->last_seen_at?->toDateTimeString());
        $this->assertDatabaseHas('server_statuses', [
            'server_id' => $server->id,
            'os_name' => 'Debian GNU/Linux 12 (bookworm)',
            'kernel_version' => '6.1.0-21-amd64',
        ]);
        $this->assertDatabaseHas('server_actions', [
            'server_id' => $server->id,
            'user_id' => $admin->id,
            'action_type' => 'server.refresh_status',
            'status' => 'succeeded',
        ]);
        $this->assertDatabaseHas('server_actions', [
            'server_id' => $server->id,
            'user_id' => $admin->id,
            'action_type' => 'docker.refresh_container_snapshots',
            'status' => 'succeeded',
        ]);
        $this->assertDatabaseHas('container_snapshots', [
            'server_id' => $server->id,
            'container_name' => 'nodepilot-web-1',
            'image' => 'nginx:1.27',
            'state' => 'running',
        ]);
        $this->assertDatabaseHas('container_snapshots', [
            'server_id' => $server->id,
            'container_name' => 'nodepilot-worker-1',
            'image' => 'nodepilot/worker:latest',
            'state' => 'exited',
        ]);
    }

    public function test_admin_can_delete_a_hetzner_server_from_the_view_page(): void
    {
        $admin = User::factory()->admin()->create();

        ProviderCredential::create([
            'name' => 'Hetzner Primary',
            'slug' => 'hetzner-primary',
            'provider_key' => 'hetzner_cloud',
            'credential_type' => 'api_token',
            'account_label' => 'Main account',
            'credentials_json' => ['token' => 'hcloud-secret-token'],
            'is_active' => true,
        ]);

        $server = Server::create([
            'name' => 'Hetzner Delete Host',
            'slug' => 'hetzner-delete-host',
            'host' => '203.0.113.50',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'provisioning_source' => 'hetzner_cloud',
            'provider_server_id' => '123456',
            'has_docker' => false,
            'is_active' => true,
        ]);

        Http::fake([
            'https://api.hetzner.cloud/v1/servers/123456' => Http::response([], 204),
        ]);

        $knownHosts = \Mockery::mock(ManagedKnownHostsService::class);
        $knownHosts->shouldReceive('removeHost')
            ->once()
            ->with('203.0.113.50');
        $this->app->instance(ManagedKnownHostsService::class, $knownHosts);

        $this->signInToPanel($admin);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertActionExists('deleteProviderServer')
            ->callAction('deleteProviderServer', data: ['confirmation' => 'wrong-name'])
            ->assertNoRedirect();

        $this->assertDatabaseHas('servers', [
            'id' => $server->getKey(),
        ]);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->callAction('deleteProviderServer', data: ['confirmation' => $server->name])
            ->assertRedirect(ServerResource::getUrl('index'));

        $this->assertDatabaseMissing('servers', [
            'id' => $server->getKey(),
        ]);

        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.hetzner.cloud/v1/servers/123456'
            && $request->method() === 'DELETE');
    }

    public function test_admin_can_delete_a_manual_server_locally_from_the_view_page(): void
    {
        $admin = User::factory()->admin()->create();

        $server = Server::create([
            'name' => 'Manual Delete Host',
            'slug' => 'manual-delete-host',
            'host' => 'manual-delete.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'provisioning_source' => 'manual',
            'has_docker' => false,
            'is_active' => true,
        ]);

        $this->signInToPanel($admin);

        $knownHosts = \Mockery::mock(ManagedKnownHostsService::class);
        $knownHosts->shouldReceive('removeHost')
            ->once()
            ->with('manual-delete.example.internal');
        $this->app->instance(ManagedKnownHostsService::class, $knownHosts);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertActionExists('deleteRecord')
            ->assertActionHidden('deleteLocalRecord')
            ->assertActionHidden('deleteProviderServer')
            ->callAction('deleteRecord', data: ['confirmation' => $server->name])
            ->assertRedirect(ServerResource::getUrl('index'));

        $this->assertDatabaseMissing('servers', [
            'id' => $server->getKey(),
        ]);
    }

    public function test_admin_can_delete_only_the_local_record_for_a_provider_deleted_hetzner_server(): void
    {
        $admin = User::factory()->admin()->create();

        ProviderCredential::create([
            'name' => 'Hetzner Primary',
            'slug' => 'hetzner-primary',
            'provider_key' => 'hetzner_cloud',
            'credential_type' => 'api_token',
            'account_label' => 'Main account',
            'credentials_json' => ['token' => 'hcloud-secret-token'],
            'is_active' => true,
        ]);

        $server = Server::create([
            'name' => 'Hetzner Local Delete Host',
            'slug' => 'hetzner-local-delete-host',
            'host' => '203.0.113.51',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'provisioning_source' => 'hetzner_cloud',
            'provider_server_id' => '654321',
            'provider_metadata_json' => [
                'labels' => [
                    'team' => 'ops',
                    'managed-by' => 'nodepilot',
                    'nodepilot-slug' => 'hetzner-local-delete-host',
                    'nodepilot-environment' => 'prod',
                ],
            ],
            'provisioning_state' => 'deleted',
            'has_docker' => false,
            'is_active' => false,
        ]);

        Http::fake();

        $this->signInToPanel($admin);

        $knownHosts = \Mockery::mock(ManagedKnownHostsService::class);
        $knownHosts->shouldReceive('removeHost')
            ->once()
            ->with('203.0.113.51');
        $this->app->instance(ManagedKnownHostsService::class, $knownHosts);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertActionExists('deleteRecord')
            ->assertActionHidden('deleteLocalRecord')
            ->assertActionHidden('deleteProviderServer')
            ->callAction('deleteRecord', data: ['confirmation' => $server->name])
            ->assertRedirect(ServerResource::getUrl('index'));

        $this->assertDatabaseMissing('servers', [
            'id' => $server->getKey(),
        ]);

        Http::assertNothingSent();
    }

    public function test_local_only_delete_does_not_uninstall_the_push_agent_before_removing_the_server_record(): void
    {
        $admin = User::factory()->admin()->create();
        $server = $this->createServerWithManagedSshKey('push-uninstall-delete-host');
        $server->forceFill([
            'runtime_telemetry_transport' => 'push',
            'runtime_telemetry_token' => 'push-delete-token',
            'ssh_user' => 'root',
        ])->save();

        $service = \Mockery::mock(UninstallRuntimeTelemetryAgentService::class);
        $service->shouldNotReceive('execute');
        $this->app->instance(UninstallRuntimeTelemetryAgentService::class, $service);

        $knownHosts = \Mockery::mock(ManagedKnownHostsService::class);
        $knownHosts->shouldReceive('removeHost')
            ->once()
            ->with($server->host);
        $this->app->instance(ManagedKnownHostsService::class, $knownHosts);

        $this->signInToPanel($admin);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertActionExists('deleteRecord')
            ->callAction('deleteRecord', data: ['confirmation' => $server->name])
            ->assertRedirect(ServerResource::getUrl('index'));

        $this->assertDatabaseMissing('servers', [
            'id' => $server->getKey(),
        ]);
    }

    public function test_provider_backed_local_delete_still_uninstalls_the_push_agent(): void
    {
        $admin = User::factory()->admin()->create();
        $server = $this->createProviderBackedServerWithManagedSshKey('push-uninstall-provider-host', 'hetzner_cloud', '777777');
        $server->forceFill([
            'runtime_telemetry_transport' => 'push',
            'runtime_telemetry_token' => 'push-delete-token',
            'ssh_user' => 'root',
        ])->save();

        ProviderCredential::create([
            'name' => 'Hetzner Primary',
            'slug' => 'hetzner-primary-push-delete',
            'provider_key' => 'hetzner_cloud',
            'credential_type' => 'api_token',
            'account_label' => 'Main account',
            'credentials_json' => ['token' => 'hcloud-secret-token'],
            'is_active' => true,
        ]);

        Http::fake([
            'https://api.hetzner.cloud/v1/servers/777777' => function ($request) {
                if ($request->method() === 'GET') {
                    return Http::response([
                        'server' => [
                            'id' => 777777,
                            'name' => 'Push Uninstall Provider Host',
                            'labels' => [
                                'managed-by' => 'nodepilot',
                                'nodepilot-slug' => 'push-uninstall-provider-host',
                            ],
                        ],
                    ], 200);
                }

                return Http::response([
                    'server' => [
                        'id' => 777777,
                        'name' => 'Push Uninstall Provider Host',
                        'labels' => [],
                    ],
                ], 200);
            },
        ]);

        $service = \Mockery::mock(UninstallRuntimeTelemetryAgentService::class);
        $service->shouldReceive('execute')
            ->once()
            ->withArgs(fn (Server $passedServer, ?User $passedUser): bool => $passedServer->is($server) && $passedUser?->is($admin))
            ->andReturn(new SshExecutionResult(0, 'Removed Nodepilot runtime telemetry agent.', ''));
        $this->app->instance(UninstallRuntimeTelemetryAgentService::class, $service);

        $knownHosts = \Mockery::mock(ManagedKnownHostsService::class);
        $knownHosts->shouldReceive('removeHost')
            ->once()
            ->with($server->host);
        $this->app->instance(ManagedKnownHostsService::class, $knownHosts);

        $this->signInToPanel($admin);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertActionExists('deleteLocalRecord')
            ->assertActionExists('deleteProviderServer')
            ->callAction('deleteLocalRecord', data: ['confirmation' => $server->name])
            ->assertRedirect(ServerResource::getUrl('index'));

        $this->assertDatabaseMissing('servers', [
            'id' => $server->getKey(),
        ]);
    }

    public function test_provider_backed_local_delete_is_blocked_when_push_agent_uninstall_fails(): void
    {
        $admin = User::factory()->admin()->create();
        $server = $this->createProviderBackedServerWithManagedSshKey('push-uninstall-provider-failure-host', 'hetzner_cloud', '888888');
        $server->forceFill([
            'runtime_telemetry_transport' => 'push',
            'runtime_telemetry_token' => 'push-delete-token',
            'ssh_user' => 'root',
        ])->save();

        $service = \Mockery::mock(UninstallRuntimeTelemetryAgentService::class);
        $service->shouldReceive('execute')
            ->once()
            ->withArgs(fn (Server $passedServer, ?User $passedUser): bool => $passedServer->is($server) && $passedUser?->is($admin))
            ->andThrow(new UninstallRuntimeTelemetryAgentException('Unable to remove the runtime telemetry agent over SSH.'));
        $this->app->instance(UninstallRuntimeTelemetryAgentService::class, $service);

        $this->signInToPanel($admin);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertActionExists('deleteLocalRecord')
            ->callAction('deleteLocalRecord', data: ['confirmation' => $server->name])
            ->assertNoRedirect();

        $this->assertDatabaseHas('servers', [
            'id' => $server->getKey(),
        ]);
    }

    public function test_local_delete_still_succeeds_when_known_hosts_cleanup_fails(): void
    {
        $admin = User::factory()->admin()->create();

        $server = Server::create([
            'name' => 'Known Hosts Failure Host',
            'slug' => 'known-hosts-failure-host',
            'host' => '198.51.100.66',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'provisioning_source' => 'manual',
            'has_docker' => false,
            'is_active' => true,
        ]);

        $knownHosts = \Mockery::mock(ManagedKnownHostsService::class);
        $knownHosts->shouldReceive('removeHost')
            ->once()
            ->with('198.51.100.66')
            ->andThrow(new \RuntimeException('The SSH known_hosts file is not writable.'));
        $this->app->instance(ManagedKnownHostsService::class, $knownHosts);

        $this->signInToPanel($admin);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertActionExists('deleteRecord')
            ->assertActionHidden('deleteLocalRecord')
            ->assertActionHidden('deleteProviderServer')
            ->callAction('deleteRecord', data: ['confirmation' => $server->name])
            ->assertRedirect(ServerResource::getUrl('index'));

        $this->assertDatabaseMissing('servers', [
            'id' => $server->getKey(),
        ]);
    }

    public function test_provider_backed_local_delete_is_blocked_when_hetzner_label_cleanup_fails(): void
    {
        $admin = User::factory()->admin()->create();

        ProviderCredential::create([
            'name' => 'Hetzner Primary',
            'slug' => 'hetzner-primary',
            'provider_key' => 'hetzner_cloud',
            'credential_type' => 'api_token',
            'account_label' => 'Main account',
            'credentials_json' => ['token' => 'hcloud-secret-token'],
            'is_active' => true,
        ]);

        $server = Server::create([
            'name' => 'Hetzner Label Cleanup Failure Host',
            'slug' => 'hetzner-label-cleanup-failure-host',
            'host' => '203.0.113.52',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'provisioning_source' => 'hetzner_cloud',
            'provider_server_id' => '999999',
            'has_docker' => false,
            'is_active' => true,
        ]);

        Http::fake([
            'https://api.hetzner.cloud/v1/servers/999999' => Http::response([
                'error' => [
                    'message' => 'cleanup failed',
                ],
            ], 500),
        ]);

        $this->signInToPanel($admin);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertActionExists('deleteLocalRecord')
            ->callAction('deleteLocalRecord', data: ['confirmation' => $server->name])
            ->assertNoRedirect();

        $this->assertDatabaseHas('servers', [
            'id' => $server->getKey(),
        ]);
    }

    public function test_delete_provider_server_action_is_hidden_for_non_provider_servers(): void
    {
        $admin = User::factory()->admin()->create();

        $server = Server::create([
            'name' => 'Manual Host',
            'slug' => 'manual-host',
            'host' => 'manual.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'provisioning_source' => 'manual',
            'has_docker' => false,
            'is_active' => true,
        ]);

        $this->signInToPanel($admin);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertActionExists('deleteRecord')
            ->assertActionHidden('deleteLocalRecord')
            ->assertActionHidden('deleteProviderServer');
    }

    public function test_admin_can_run_a_whitelist_based_container_action_from_the_view_page(): void
    {
        $admin = User::factory()->admin()->create();
        $server = $this->createServerWithManagedSshKey('container-action-host');
        $server->forceFill(['has_docker' => true])->save();
        $snapshot = ContainerSnapshot::create([
            'server_id' => $server->id,
            'container_name' => 'nodepilot-web-1',
            'container_id' => 'sha256:web',
            'image' => 'nginx:1.27',
            'state' => 'running',
            'status_text' => 'Up 1 hour',
            'ports_json' => ['0.0.0.0:80->80/tcp'],
            'collected_at' => now(),
        ]);

        $service = \Mockery::mock(ExecuteDockerContainerActionService::class);
        $service->shouldReceive('execute')
            ->once()
            ->withArgs(fn (Server $passedServer, int $containerSnapshotId, string $operation, ?User $passedUser): bool => $passedServer->is($server)
                && $containerSnapshotId === $snapshot->id
                && $operation === 'restart'
                && $passedUser?->is($admin))
            ->andReturn(new SshExecutionResult(0, 'nodepilot-web-1', ''));
        $this->app->instance(ExecuteDockerContainerActionService::class, $service);

        $refreshSnapshots = \Mockery::mock(RefreshDockerContainerSnapshotsService::class);
        $refreshSnapshots->shouldReceive('refresh')
            ->once()
            ->withArgs(fn (Server $passedServer, ?User $passedUser): bool => $passedServer->is($server) && $passedUser?->is($admin))
            ->andReturn(new EloquentCollection([$snapshot]));
        $this->app->instance(RefreshDockerContainerSnapshotsService::class, $refreshSnapshots);

        $this->signInToPanel($admin);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertSee('nodepilot-web-1')
            ->call('runContainerActionForSnapshot', (string) $snapshot->id, 'restart');
    }

    public function test_viewer_cannot_access_the_container_logs_page(): void
    {
        $viewer = User::factory()->viewer()->create();
        $server = $this->createServerWithManagedSshKey('container-logs-viewer-host');
        $server->forceFill(['has_docker' => true])->save();
        ContainerSnapshot::create([
            'server_id' => $server->id,
            'container_name' => 'nodepilot-web-1',
            'container_id' => 'sha256:web',
            'image' => 'nginx:1.27',
            'state' => 'running',
            'status_text' => 'Up 1 hour',
            'ports_json' => ['0.0.0.0:80->80/tcp'],
            'collected_at' => now(),
        ]);

        $this->signInToPanel($viewer);

        $this->get(ServerResource::getUrl('logs', ['record' => $server]))
            ->assertForbidden();
    }

    public function test_admin_can_view_container_logs_from_the_dedicated_page(): void
    {
        $admin = User::factory()->admin()->create();
        $server = $this->createServerWithManagedSshKey('container-logs-admin-host');
        $server->forceFill(['has_docker' => true])->save();
        $snapshot = ContainerSnapshot::create([
            'server_id' => $server->id,
            'container_name' => 'nodepilot-web-1',
            'container_id' => 'sha256:web',
            'image' => 'nginx:1.27',
            'state' => 'running',
            'status_text' => 'Up 1 hour',
            'ports_json' => ['0.0.0.0:80->80/tcp'],
            'collected_at' => now(),
        ]);

        $service = \Mockery::mock(ReadOnlyDockerContainerLogsService::class);
        $service->shouldReceive('view')
            ->once()
            ->withArgs(fn (Server $passedServer, int $containerSnapshotId, ?User $passedUser): bool => $passedServer->is($server)
                && $containerSnapshotId === $snapshot->id
                && $passedUser?->is($admin))
            ->andReturn("line 1\nline 2\n");
        $this->app->instance(ReadOnlyDockerContainerLogsService::class, $service);

        $this->signInToPanel($admin);

        Livewire::test(ViewContainerLogs::class, ['record' => $server->getKey()])
            ->assertSee('Read-only container logs')
            ->assertSee('Known containers')
            ->assertSee('nodepilot-web-1')
            ->assertSee('line 1')
            ->assertSee('line 2');
    }

    public function test_admin_can_view_container_logs_from_the_server_view_modal(): void
    {
        $admin = User::factory()->admin()->create();
        $server = $this->createServerWithManagedSshKey('container-logs-modal-host');
        $server->forceFill(['has_docker' => true])->save();
        $snapshot = ContainerSnapshot::create([
            'server_id' => $server->id,
            'container_name' => 'nodepilot-web-1',
            'container_id' => 'sha256:web',
            'image' => 'nginx:1.27',
            'state' => 'running',
            'status_text' => 'Up 1 hour',
            'ports_json' => ['0.0.0.0:80->80/tcp'],
            'collected_at' => now(),
        ]);

        $service = \Mockery::mock(ReadOnlyDockerContainerLogsService::class);
        $service->shouldReceive('view')
            ->once()
            ->withArgs(fn (Server $passedServer, int $containerSnapshotId, ?User $passedUser): bool => $passedServer->is($server)
                && $containerSnapshotId === $snapshot->id
                && $passedUser?->is($admin))
            ->andReturn("line 1\nline 2\n");
        $this->app->instance(ReadOnlyDockerContainerLogsService::class, $service);

        $this->signInToPanel($admin);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->call('openContainerLogsModal', (string) $snapshot->id)
            ->assertSet('isContainerLogsModalOpen', true)
            ->assertSet('containerLogsContainerName', 'nodepilot-web-1')
            ->assertSee('Container Logs')
            ->assertSee('line 1')
            ->assertSee('line 2');
    }

    public function test_view_page_shows_missing_status_when_no_snapshot_exists(): void
    {
        $viewer = User::factory()->viewer()->create();
        $server = Server::create([
            'name' => 'No Status Host',
            'slug' => 'no-status-host',
            'host' => 'nostatus.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'environment' => 'lab',
            'has_docker' => false,
            'is_active' => true,
        ]);

        $this->signInToPanel($viewer);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertSee('Missing')
            ->assertSee('Not collected yet');
    }

    public function test_list_page_surfaces_stale_status_summary(): void
    {
        Carbon::setTestNow('2026-04-06 12:00:00');

        $viewer = User::factory()->viewer()->create();
        $server = Server::create([
            'name' => 'Stale Host',
            'slug' => 'stale-host',
            'host' => 'stale.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'has_docker' => true,
            'is_active' => true,
        ]);

        ServerStatus::create([
            'server_id' => $server->id,
            'os_name' => 'Debian GNU/Linux 12 (bookworm)',
            'os_version' => '12',
            'kernel_version' => '6.1.0-21-amd64',
            'uptime_seconds' => 9000,
            'cpu_load_1' => 0.10,
            'cpu_load_5' => 0.20,
            'cpu_load_15' => 0.30,
            'memory_total_mb' => 16000,
            'memory_used_mb' => 2800,
            'disk_total_kb' => 50000000,
            'disk_used_kb' => 15000000,
            'filesystem' => '/dev/vda1',
            'mount_point' => '/',
            'collected_at' => now()->subMinutes(45),
        ]);

        $this->signInToPanel($viewer);

        Livewire::test(ListServers::class)
            ->assertSeeHtml('wire:poll.2s')
            ->assertSee('Stale')
            ->assertSee('2026-04-06 11:15:00');
    }

    public function test_view_page_shows_recent_server_action_history_for_the_current_server(): void
    {
        Carbon::setTestNow('2026-04-06 12:00:00');

        $admin = User::factory()->admin()->create(['name' => 'Ops Admin']);
        $server = $this->createServerWithManagedSshKey('history-host');
        $otherServer = $this->createServerWithManagedSshKey('other-history-host');

        ServerAction::create([
            'server_id' => $server->id,
            'user_id' => $admin->id,
            'action_type' => 'docker.container.restart',
            'target_type' => 'container',
            'target_name' => 'nodepilot-web-1',
            'status' => ServerAction::STATUS_SUCCEEDED,
            'output_text' => 'Container restarted successfully.',
            'started_at' => now()->subMinutes(2),
            'finished_at' => now()->subMinutes(2)->addSeconds(4),
        ]);

        ServerAction::create([
            'server_id' => $server->id,
            'user_id' => null,
            'action_type' => 'server.refresh_status',
            'target_type' => 'server',
            'target_name' => $server->name,
            'status' => ServerAction::STATUS_FAILED,
            'error_text' => 'SSH handshake timed out.',
            'started_at' => now()->subMinute(),
            'finished_at' => now()->subMinute()->addSeconds(9),
        ]);

        ServerAction::create([
            'server_id' => $otherServer->id,
            'user_id' => $admin->id,
            'action_type' => 'docker.container.stop',
            'target_type' => 'container',
            'target_name' => 'other-service',
            'status' => ServerAction::STATUS_SUCCEEDED,
            'output_text' => 'Should not appear.',
            'started_at' => now()->subSeconds(30),
            'finished_at' => now()->subSeconds(28),
        ]);

        $this->signInToPanel($admin);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertSee('Docker Container Restart')
            ->assertSee('Server Refresh Status')
            ->assertSee('Details available')
            ->assertSee('View')
            ->assertSee('Target')
            ->assertSee('Started')
            ->assertSee('Duration')
            ->assertSee('Succeeded')
            ->assertSee('Failed')
            ->assertSee('nodepilot-web-1')
            ->assertSee($server->name)
            ->assertSee('Ops Admin')
            ->assertSee('System')
            ->assertSee('ms')
            ->assertDontSee('SSH handshake timed out.')
            ->assertDontSee('other-service')
            ->assertDontSee('Should not appear.');
    }

    public function test_view_page_can_open_action_history_details_modal(): void
    {
        Carbon::setTestNow('2026-04-06 12:00:00');

        $admin = User::factory()->admin()->create(['name' => 'Ops Admin']);
        $server = $this->createServerWithManagedSshKey('history-modal-host');

        $action = ServerAction::create([
            'server_id' => $server->id,
            'user_id' => $admin->id,
            'action_type' => 'docker.refresh_container_snapshots',
            'target_type' => 'server',
            'target_name' => $server->name,
            'status' => ServerAction::STATUS_SUCCEEDED,
            'output_text' => '{"Status":"Up 22 hours"}',
            'started_at' => now()->subMinute(),
            'finished_at' => now()->subMinute()->addSeconds(3),
        ]);

        $this->signInToPanel($admin);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->call('openActionHistoryModal', (string) $action->id)
            ->assertSet('isActionHistoryModalOpen', true)
            ->assertSet('selectedActionHistory.action_label', 'Docker Refresh Container Snapshots')
            ->assertSee('Docker Refresh Container Snapshots')
            ->assertSee($server->name)
            ->assertSee('Ops Admin')
            ->assertSee('Up 22 hours');
    }

    public function test_view_page_refreshes_open_action_history_details_during_live_polling(): void
    {
        Carbon::setTestNow('2026-04-06 12:00:00');

        $admin = User::factory()->admin()->create(['name' => 'Ops Admin']);
        $server = $this->createServerWithManagedSshKey('history-live-refresh-host');

        $action = ServerAction::create([
            'server_id' => $server->id,
            'user_id' => null,
            'action_type' => 'server.install_runtime_telemetry_agent',
            'target_type' => 'server',
            'target_name' => $server->name,
            'status' => ServerAction::STATUS_RUNNING,
            'output_text' => 'Preparing installer...',
            'started_at' => now()->subSeconds(10),
        ]);

        $this->signInToPanel($admin);

        $component = Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->call('openActionHistoryModal', (string) $action->id)
            ->assertSet('selectedActionHistory.output_detail.content', 'Preparing installer...');

        $action->forceFill([
            'status' => ServerAction::STATUS_PENDING,
            'output_text' => "Preparing installer...\nRetry scheduled.",
            'error_text' => 'Connection timed out during banner exchange',
            'finished_at' => now(),
            'duration_ms' => 10000,
        ])->save();

        $component
            ->call('refreshLiveData')
            ->assertSet('selectedActionHistory.status_label', 'Pending')
            ->assertSee('Retry scheduled.')
            ->assertSee('Connection timed out during banner exchange');
    }

    public function test_view_page_action_history_can_show_all_rows_and_filter_by_target(): void
    {
        Carbon::setTestNow('2026-04-06 12:00:00');

        $admin = User::factory()->admin()->create(['name' => 'Ops Admin']);
        $server = $this->createServerWithManagedSshKey('history-all-host');

        foreach (range(1, 30) as $index) {
            ServerAction::create([
                'server_id' => $server->id,
                'user_id' => $admin->id,
                'action_type' => 'server.refresh_status',
                'target_type' => 'server',
                'target_name' => $index === 30 ? 'legacy-target' : 'server-target-'.$index,
                'status' => ServerAction::STATUS_SUCCEEDED,
                'output_text' => 'Action completed.',
                'started_at' => now()->subMinutes($index),
                'finished_at' => now()->subMinutes($index)->addSecond(),
                'duration_ms' => 1000,
            ]);
        }

        $this->signInToPanel($admin);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertDontSee('legacy-target')
            ->set('actionHistoryPerPage', '100')
            ->assertSee('legacy-target')
            ->set('actionHistoryTargetFilter', 'legacy-target')
            ->assertSee('legacy-target')
            ->assertDontSee('server-target-1');
    }

    public function test_view_page_action_history_supports_sorting_and_filtering_by_actor_and_status(): void
    {
        Carbon::setTestNow('2026-04-06 12:00:00');

        $alpha = User::factory()->admin()->create(['name' => 'Alpha Admin']);
        $zeta = User::factory()->admin()->create(['name' => 'Zeta Admin']);
        $server = $this->createServerWithManagedSshKey('history-filters-host');

        ServerAction::create([
            'server_id' => $server->id,
            'user_id' => $zeta->id,
            'action_type' => 'docker.container.restart',
            'target_type' => 'container',
            'target_name' => 'zeta-target',
            'status' => ServerAction::STATUS_SUCCEEDED,
            'started_at' => now()->subMinutes(3),
            'finished_at' => now()->subMinutes(3)->addSecond(),
            'duration_ms' => 1000,
        ]);

        ServerAction::create([
            'server_id' => $server->id,
            'user_id' => $alpha->id,
            'action_type' => 'docker.container.stop',
            'target_type' => 'container',
            'target_name' => 'alpha-target',
            'status' => ServerAction::STATUS_FAILED,
            'error_text' => 'Failure output.',
            'started_at' => now()->subMinutes(2),
            'finished_at' => now()->subMinutes(2)->addSecond(),
            'duration_ms' => 1000,
        ]);

        ServerAction::create([
            'server_id' => $server->id,
            'user_id' => null,
            'action_type' => 'server.refresh_status',
            'target_type' => 'server',
            'target_name' => 'system-target',
            'status' => ServerAction::STATUS_RUNNING,
            'started_at' => now()->subMinute(),
        ]);

        $this->signInToPanel($alpha);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->call('sortActionHistoryBy', 'target')
            ->assertSeeInOrder(['alpha-target', 'system-target', 'zeta-target'])
            ->set('actionHistoryActorFilter', 'system')
            ->assertSee('system-target')
            ->assertDontSee('alpha-target')
            ->assertDontSee('zeta-target')
            ->set('actionHistoryActorFilter', '')
            ->set('actionHistoryStatusFilter', ServerAction::STATUS_FAILED)
            ->assertSee('alpha-target')
            ->assertDontSee('system-target')
            ->assertDontSee('zeta-target');
    }

    public function test_view_page_formats_server_status_output_into_sections_in_action_history_modal(): void
    {
        Carbon::setTestNow('2026-04-06 12:00:00');

        $admin = User::factory()->admin()->create(['name' => 'Ops Admin']);
        $server = $this->createServerWithManagedSshKey('history-sections-host');

        $action = ServerAction::create([
            'server_id' => $server->id,
            'user_id' => null,
            'action_type' => 'server.refresh_status',
            'target_type' => 'server',
            'target_name' => $server->name,
            'status' => ServerAction::STATUS_SUCCEEDED,
            'output_text' => "__NODEPILOT_SECTION__:os_release\nDebian GNU/Linux 13\n__NODEPILOT_SECTION__:docker_version\n29.3.1\n",
            'started_at' => now()->subMinute(),
            'finished_at' => now()->subMinute()->addSeconds(2),
        ]);

        $this->signInToPanel($admin);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->call('openActionHistoryModal', (string) $action->id)
            ->assertSee('Os Release')
            ->assertSee('Docker Version')
            ->assertSee('Debian GNU/Linux 13')
            ->assertSee('29.3.1')
            ->assertDontSee('__NODEPILOT_SECTION__:os_release');
    }

    public function test_view_page_shows_registered_compose_projects_and_linked_containers(): void
    {
        $viewer = User::factory()->viewer()->create();
        $server = $this->createServerWithManagedSshKey('compose-tab-host');

        $project = DockerProject::create([
            'server_id' => $server->id,
            'name' => 'Nodepilot',
            'path' => '/srv/nodepilot',
            'compose_file' => 'compose.yaml',
            'is_managed' => true,
            'last_deployed_at' => Carbon::parse('2026-04-06 11:30:00'),
        ]);

        ContainerSnapshot::create([
            'server_id' => $server->id,
            'docker_project_id' => $project->id,
            'container_name' => 'nodepilot-web-1',
            'container_id' => 'sha256:web',
            'image' => 'nginx:1.27',
            'state' => 'running',
            'status_text' => 'Up 1 hour',
            'ports_json' => ['0.0.0.0:80->80/tcp'],
            'collected_at' => now(),
        ]);

        DockerProject::create([
            'server_id' => $server->id,
            'name' => 'Fail2Ban UI',
            'path' => '/opt/fail2ban-ui',
            'compose_file' => 'compose.yml',
            'is_managed' => false,
        ]);

        $this->signInToPanel($viewer);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->assertSee('Compose Projects')
            ->assertSee('Nodepilot')
            ->assertSee('/srv/nodepilot')
            ->assertSee('compose.yaml')
            ->assertSee('Managed')
            ->assertSee('Linked')
            ->assertSee('1')
            ->assertSee('Fail2Ban UI')
            ->assertSee('Inventory only')
            ->assertSee('Not recorded');
    }

    public function test_view_page_can_open_compose_project_details_modal(): void
    {
        $viewer = User::factory()->viewer()->create();
        $server = $this->createServerWithManagedSshKey('compose-modal-host');

        $project = DockerProject::create([
            'server_id' => $server->id,
            'name' => 'Nodepilot',
            'path' => '/home/roger/nodepilot-test',
            'compose_file' => 'compose.yaml',
            'is_managed' => true,
            'last_deployed_at' => Carbon::parse('2026-04-06 11:30:00'),
        ]);

        ContainerSnapshot::create([
            'server_id' => $server->id,
            'docker_project_id' => $project->id,
            'container_name' => 'nodepilot-web-1',
            'container_id' => 'sha256:web',
            'image' => 'nginx:1.27',
            'state' => 'running',
            'status_text' => 'Up 1 hour',
            'ports_json' => ['0.0.0.0:80->80/tcp'],
            'collected_at' => now(),
        ]);

        $this->signInToPanel($viewer);

        Livewire::test(ViewServer::class, ['record' => $server->getKey()])
            ->call('openComposeProjectModal', 'Nodepilot')
            ->assertSet('isComposeProjectModalOpen', true)
            ->assertSet('selectedComposeProject.name', 'Nodepilot')
            ->assertSee('/home/roger/nodepilot-test')
            ->assertSee('compose.yaml')
            ->assertSee('nodepilot-web-1')
            ->assertSee('nginx:1.27')
            ->assertSee('Up 1 hour');
    }

    protected function createServerWithManagedSshKey(string $slug): Server
    {
        $privateKeyPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('nodepilot-server-resource-', true);
        file_put_contents($privateKeyPath, 'PRIVATE KEY');
        chmod($privateKeyPath, 0600);

        $sshKey = SshKey::create([
            'name' => 'Managed key '.$slug,
            'slug' => $slug.'-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:'.$slug,
            'public_key' => 'ssh-ed25519 AAAAC3NzaServerResource server-resource@example',
            'private_key_reference' => $privateKeyPath,
            'storage_driver' => 'system_path',
            'generated_by_system' => true,
            'is_active' => true,
        ]);

        return Server::create([
            'name' => Str::of($slug)->replace('-', ' ')->title()->value(),
            'slug' => $slug,
            'host' => $slug.'.example.internal',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'nodepilot',
            'auth_method' => 'ssh_key',
            'ssh_key_id' => $sshKey->id,
            'environment' => 'lab',
            'has_docker' => false,
            'is_active' => true,
        ]);
    }

    protected function createProviderBackedServerWithManagedSshKey(string $slug, string $providerKey, string $providerServerId): Server
    {
        $server = $this->createServerWithManagedSshKey($slug);

        $server->forceFill([
            'provisioning_source' => $providerKey,
            'provider_server_id' => $providerServerId,
        ])->save();

        return $server->fresh();
    }

    protected function sampleProbeOutput(): string
    {
        return <<<'OUTPUT'
__NODEPILOT_SECTION__:os_release
PRETTY_NAME="Debian GNU/Linux 12 (bookworm)"
NAME="Debian GNU/Linux"
VERSION_ID="12"
VERSION="12 (bookworm)"
__NODEPILOT_SECTION__:kernel
6.1.0-21-amd64
__NODEPILOT_SECTION__:uptime
7123.44 19222.10
__NODEPILOT_SECTION__:loadavg
0.15 0.22 0.31 1/212 1024
__NODEPILOT_SECTION__:memory
               total        used        free      shared  buff/cache   available
Mem:           15926        2483        9135           9        4307       13443
Swap:           2047           0        2047
__NODEPILOT_SECTION__:disk
Filesystem     1024-blocks     Used Available Capacity Mounted on
/dev/vda1         51475008 12538880  36257792      26% /
__NODEPILOT_SECTION__:docker_version
28.0.4
__NODEPILOT_SECTION__:docker_compose_version
2.35.1
OUTPUT;
    }

    protected function sampleDockerSnapshotOutput(): string
    {
        return <<<'OUTPUT'
{"ID":"sha256:container-web","Image":"nginx:1.27","Command":"nginx -g 'daemon off;'","CreatedAt":"2026-04-06 12:00:00 +0000 UTC","RunningFor":"2 hours ago","Ports":"0.0.0.0:80->80/tcp","Status":"Up 2 hours","Size":"0B","Names":"nodepilot-web-1","Labels":"","Mounts":"","Networks":"bridge","State":"running"}
{"ID":"sha256:container-worker","Image":"nodepilot/worker:latest","Command":"php artisan queue:work","CreatedAt":"2026-04-06 10:50:00 +0000 UTC","RunningFor":"3 hours ago","Ports":"","Status":"Exited (0) 10 minutes ago","Size":"0B","Names":"nodepilot-worker-1","Labels":"","Mounts":"","Networks":"bridge","State":"exited"}
OUTPUT;
    }
}

final readonly class ServerResourceFakeRunner implements SshCommandRunner
{
    /**
     * @param  array<class-string<SshCommand>, SshExecutionResult>  $results
     */
    public function __construct(private array $results) {}

    public function run(Server $server, SshCommand $command): SshExecutionResult
    {
        return $this->results[$command::class]
            ?? new SshExecutionResult(1, '', sprintf('No fake SSH result configured for [%s].', $command::class));
    }
}
