<?php

namespace Tests\Feature;

use App\Domain\Provisioning\SyncProviderInventoryService;
use App\Domain\Ssh\ManagedKnownHostsService;
use App\Models\ContainerSnapshot;
use App\Models\DiscoveredProviderServer;
use App\Models\DockerProject;
use App\Models\ProviderCredential;
use App\Models\Server;
use App\Models\ServerStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProviderInventorySyncTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_inventory_sync_updates_known_servers_and_marks_missing_servers_as_deleted(): void
    {
        Carbon::setTestNow('2026-04-10 12:00:00');

        ProviderCredential::create([
            'name' => 'Hetzner Primary',
            'slug' => 'hetzner-primary',
            'provider_key' => 'hetzner_cloud',
            'credential_type' => 'api_token',
            'account_label' => 'Main account',
            'credentials_json' => ['token' => 'hcloud-secret-token'],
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

        $existingHetzner = Server::create([
            'name' => 'Hetzner Existing',
            'slug' => 'hetzner-existing',
            'host' => '203.0.113.10',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'provisioning_source' => 'hetzner_cloud',
            'provider_server_id' => '123456',
            'provisioning_state' => 'managed',
            'provider_metadata_json' => ['status' => 'off'],
            'has_docker' => false,
            'is_active' => true,
        ]);

        $missingHetzner = Server::create([
            'name' => 'Hetzner Missing',
            'slug' => 'hetzner-missing',
            'host' => '203.0.113.11',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'provisioning_source' => 'hetzner_cloud',
            'provider_server_id' => '999999',
            'provisioning_state' => 'managed',
            'provider_metadata_json' => ['status' => 'running'],
            'has_docker' => false,
            'is_active' => true,
        ]);

        $existingUpCloud = Server::create([
            'name' => 'UpCloud Existing',
            'slug' => 'upcloud-existing',
            'host' => '198.51.100.20',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'provisioning_source' => 'upcloud',
            'provider_server_id' => '00c78863-db86-44ea-af70-d6edc4d162bf',
            'provisioning_state' => 'managed',
            'provider_metadata_json' => [
                'state' => 'maintenance',
                'nodepilot' => [
                    'public_ipv4' => '198.51.100.20',
                    'public_ipv6' => '2001:db8::20',
                    'image_name' => 'Ubuntu 24.04',
                    'labels' => [
                        'managed-by' => 'nodepilot',
                    ],
                ],
                'ip_addresses' => [
                    'ip_address' => [
                        ['access' => 'public', 'address' => '198.51.100.20', 'family' => 'IPv4'],
                        ['access' => 'public', 'address' => '2001:db8::20', 'family' => 'IPv6'],
                    ],
                ],
            ],
            'has_docker' => false,
            'is_active' => true,
        ]);

        $missingUpCloud = Server::create([
            'name' => 'UpCloud Missing',
            'slug' => 'upcloud-missing',
            'host' => '198.51.100.21',
            'port' => 22,
            'connection_type' => 'ssh',
            'ssh_user' => 'root',
            'auth_method' => 'ssh_key',
            'environment' => 'prod',
            'provisioning_source' => 'upcloud',
            'provider_server_id' => 'missing-upcloud-id',
            'provisioning_state' => 'managed',
            'provider_metadata_json' => ['state' => 'started'],
            'runtime_telemetry_transport' => 'push',
            'runtime_telemetry_token' => 'push-token',
            'provisioned_at' => '2026-04-09 10:00:00',
            'managed_at' => '2026-04-09 10:30:00',
            'has_docker' => false,
            'is_active' => true,
        ]);

        $project = DockerProject::create([
            'server_id' => $missingUpCloud->id,
            'name' => 'stale-compose',
            'path' => '/opt/stale-compose',
            'compose_file' => 'compose.yml',
            'is_managed' => true,
            'last_deployed_at' => '2026-04-09 11:00:00',
        ]);

        ContainerSnapshot::create([
            'server_id' => $missingUpCloud->id,
            'docker_project_id' => $project->id,
            'container_name' => 'stale-container',
            'container_id' => 'sha256:stale',
            'image' => 'nginx:latest',
            'state' => 'running',
            'status_text' => 'Up 1 hour',
            'ports_json' => ['80/tcp'],
            'collected_at' => now(),
        ]);

        ServerStatus::create([
            'server_id' => $missingUpCloud->id,
            'os_name' => 'Debian GNU/Linux 12 (bookworm)',
            'os_version' => '12',
            'kernel_version' => '6.1.0-21-amd64',
            'uptime_seconds' => 7200,
            'cpu_load_1' => 0.15,
            'cpu_load_5' => 0.22,
            'cpu_load_15' => 0.31,
            'memory_total_mb' => 16000,
            'memory_used_mb' => 2400,
            'disk_total_kb' => 100000,
            'disk_used_kb' => 25000,
            'filesystem' => '/dev/vda1',
            'mount_point' => '/',
            'docker_version' => '28.0.4',
            'docker_compose_version' => '2.35.1',
            'collected_at' => now(),
        ]);

        $missingUpCloud->forceFill([
            'last_status' => 'online',
            'last_seen_at' => now(),
            'has_docker' => true,
        ])->save();

        Http::fake(function (Request $request) {
            if ($request->url() === 'https://api.hetzner.cloud/v1/servers?page=1&per_page=50') {
                return Http::response([
                    'servers' => [
                        [
                            'id' => 123456,
                            'name' => 'Hetzner Existing',
                            'status' => 'running',
                            'server_type' => ['name' => 'cx22'],
                            'image' => ['name' => 'ubuntu-24.04', 'description' => 'Ubuntu 24.04'],
                            'public_net' => [
                                'ipv4' => ['ip' => '203.0.113.10'],
                                'ipv6' => ['ip' => '2001:db8::10'],
                            ],
                            'datacenter' => [
                                'location' => ['name' => 'fsn1'],
                            ],
                        ],
                    ],
                    'meta' => ['pagination' => ['next_page' => null]],
                ], 200);
            }

            if ($request->url() === 'https://api.upcloud.com/1.3/server') {
                return Http::response([
                    'servers' => [
                        'server' => [
                            [
                                'uuid' => '00c78863-db86-44ea-af70-d6edc4d162bf',
                                'title' => 'UpCloud Existing',
                                'state' => 'started',
                                'zone' => 'se-sto1',
                                'plan' => '1xCPU-2GB',
                                'labels' => [
                                    'label' => [
                                        ['key' => 'managed-by', 'value' => 'nodepilot'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ], 200);
            }

            if ($request->url() === 'https://api.upcloud.com/1.3/server/00c78863-db86-44ea-af70-d6edc4d162bf') {
                return Http::response([
                    'server' => [
                        'uuid' => '00c78863-db86-44ea-af70-d6edc4d162bf',
                        'title' => 'UpCloud Existing',
                        'state' => 'started',
                        'zone' => 'se-sto1',
                        'plan' => '1xCPU-2GB',
                        'labels' => [
                            'label' => [
                                ['key' => 'managed-by', 'value' => 'nodepilot'],
                            ],
                        ],
                        'ip_addresses' => [
                            'ip_address' => [
                                ['access' => 'public', 'address' => null, 'family' => 'IPv4'],
                                ['access' => 'public', 'address' => '', 'family' => 'IPv6'],
                            ],
                        ],
                        'nodepilot' => [
                            'location_code' => 'se-sto1',
                        ],
                    ],
                ], 200);
            }

            return Http::response([], 404);
        });

        $knownHosts = \Mockery::mock(ManagedKnownHostsService::class);
        $knownHosts->shouldReceive('removeHost')
            ->once()
            ->with('203.0.113.11');
        $knownHosts->shouldReceive('removeHost')
            ->once()
            ->with('198.51.100.21');
        $this->app->instance(ManagedKnownHostsService::class, $knownHosts);

        $hetznerSummary = app(SyncProviderInventoryService::class)->syncProvider('hetzner_cloud');
        $upcloudSummary = app(SyncProviderInventoryService::class)->syncProvider('upcloud');

        $existingHetzner->refresh();
        $missingHetzner->refresh();
        $existingUpCloud->refresh();
        $missingUpCloud->refresh();

        $this->assertSame(['provider' => 'hetzner_cloud', 'updated' => 1, 'deleted' => 1, 'restored' => 0], $hetznerSummary);
        $this->assertSame(['provider' => 'upcloud', 'updated' => 1, 'deleted' => 1, 'restored' => 0], $upcloudSummary);

        $this->assertSame('running', $existingHetzner->provider_metadata_json['status'] ?? null);
        $this->assertSame('2026-04-10 12:00:00', $existingHetzner->provider_metadata_refreshed_at?->toDateTimeString());
        $this->assertSame('managed', $existingHetzner->provisioning_state);
        $this->assertTrue($existingHetzner->is_active);

        $this->assertSame('started', $existingUpCloud->provider_metadata_json['state'] ?? null);
        $this->assertSame('198.51.100.20', $existingUpCloud->provider_metadata_json['nodepilot']['public_ipv4'] ?? null);
        $this->assertSame('2001:db8::20', $existingUpCloud->provider_metadata_json['nodepilot']['public_ipv6'] ?? null);
        $this->assertSame('198.51.100.20', data_get($existingUpCloud->provider_metadata_json, 'ip_addresses.ip_address.0.address'));
        $this->assertSame('2001:db8::20', data_get($existingUpCloud->provider_metadata_json, 'ip_addresses.ip_address.1.address'));
        $this->assertSame('se-sto1', $existingUpCloud->provider_metadata_json['nodepilot']['location_code'] ?? null);
        $this->assertSame('Ubuntu 24.04', $existingUpCloud->provider_metadata_json['nodepilot']['image_name'] ?? null);
        $this->assertSame('2026-04-10 12:00:00', $existingUpCloud->provider_metadata_refreshed_at?->toDateTimeString());
        $this->assertSame('managed', $existingUpCloud->provisioning_state);
        $this->assertTrue($existingUpCloud->is_active);

        $this->assertSame('deleted', $missingHetzner->provisioning_state);
        $this->assertFalse($missingHetzner->is_active);
        $this->assertNull($missingHetzner->provider_metadata_json);
        $this->assertNull($missingHetzner->provider_metadata_refreshed_at);
        $this->assertNull($missingHetzner->last_status);

        $this->assertSame('deleted', $missingUpCloud->provisioning_state);
        $this->assertFalse($missingUpCloud->is_active);
        $this->assertNull($missingUpCloud->provider_metadata_json);
        $this->assertNull($missingUpCloud->provider_metadata_refreshed_at);
        $this->assertNull($missingUpCloud->provisioned_at);
        $this->assertNull($missingUpCloud->managed_at);
        $this->assertSame('ssh', $missingUpCloud->runtime_telemetry_transport);
        $this->assertNull($missingUpCloud->runtime_telemetry_token);
        $this->assertFalse($missingUpCloud->has_docker);
        $this->assertNull($missingUpCloud->last_status);
        $this->assertNull($missingUpCloud->last_seen_at);
        $this->assertSame(0, $missingUpCloud->statuses()->count());
        $this->assertSame(0, $missingUpCloud->containerSnapshots()->count());
        $this->assertSame(0, $missingUpCloud->dockerProjects()->count());
    }

    public function test_inventory_sync_upserts_discovered_provider_servers_and_resolves_stale_pending_entries(): void
    {
        Carbon::setTestNow('2026-04-11 09:00:00');

        ProviderCredential::create([
            'name' => 'Hetzner Primary',
            'slug' => 'hetzner-primary',
            'provider_key' => 'hetzner_cloud',
            'credential_type' => 'api_token',
            'account_label' => 'Main account',
            'credentials_json' => ['token' => 'hcloud-secret-token'],
            'is_active' => true,
        ]);

        DiscoveredProviderServer::create([
            'provider_key' => 'hetzner_cloud',
            'provider_server_id' => 'old-remote',
            'server_name' => 'Old Remote',
            'preferred_host' => '203.0.113.200',
            'first_discovered_at' => now()->subDay(),
            'last_seen_at' => now()->subDay(),
        ]);

        Http::fake([
            'https://api.hetzner.cloud/v1/servers?page=1&per_page=50' => Http::response([
                'servers' => [
                    [
                        'id' => 111111,
                        'name' => 'Freshly Discovered',
                        'status' => 'running',
                        'server_type' => ['name' => 'cx22'],
                        'image' => ['name' => 'ubuntu-24.04'],
                        'public_net' => [
                            'ipv4' => ['ip' => '203.0.113.111'],
                            'ipv6' => ['ip' => '2001:db8::111'],
                        ],
                        'datacenter' => [
                            'location' => ['name' => 'fsn1'],
                        ],
                    ],
                ],
                'meta' => ['pagination' => ['next_page' => null]],
            ], 200),
        ]);

        $knownHosts = \Mockery::mock(ManagedKnownHostsService::class);
        $knownHosts->shouldReceive('removeHost')->never();
        $this->app->instance(ManagedKnownHostsService::class, $knownHosts);

        app(SyncProviderInventoryService::class)->syncProvider('hetzner_cloud');

        $fresh = DiscoveredProviderServer::query()
            ->where('provider_key', 'hetzner_cloud')
            ->where('provider_server_id', '111111')
            ->firstOrFail();

        $stale = DiscoveredProviderServer::query()
            ->where('provider_key', 'hetzner_cloud')
            ->where('provider_server_id', 'old-remote')
            ->firstOrFail();

        $this->assertSame('Freshly Discovered', $fresh->server_name);
        $this->assertSame('203.0.113.111', $fresh->preferred_host);
        $this->assertSame('203.0.113.111', $fresh->public_ipv4);
        $this->assertSame('fsn1', $fresh->region);
        $this->assertSame('running', $fresh->provider_status);
        $this->assertSame('2026-04-11 09:00:00', $fresh->first_discovered_at?->toDateTimeString());
        $this->assertSame('2026-04-11 09:00:00', $fresh->last_seen_at?->toDateTimeString());
        $this->assertNull($fresh->resolved_at);

        $this->assertSame('provider_missing', $stale->resolution);
        $this->assertSame('2026-04-11 09:00:00', $stale->resolved_at?->toDateTimeString());
    }
}
