<?php

namespace Tests\Feature;

use App\Domain\Provisioning\SyncProviderInventoryService;
use App\Models\ProviderCredential;
use App\Models\Server;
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
            'provider_metadata_json' => ['state' => 'maintenance'],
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
            'has_docker' => false,
            'is_active' => true,
        ]);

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
                                'ip_addresses' => [
                                    'ip_address' => [
                                        ['access' => 'public', 'address' => '198.51.100.20', 'family' => 'IPv4'],
                                        ['access' => 'public', 'address' => '2001:db8::20', 'family' => 'IPv6'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ], 200);
            }

            return Http::response([], 404);
        });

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
        $this->assertSame('se-sto1', $existingUpCloud->provider_metadata_json['nodepilot']['location_code'] ?? null);
        $this->assertSame('2026-04-10 12:00:00', $existingUpCloud->provider_metadata_refreshed_at?->toDateTimeString());
        $this->assertSame('managed', $existingUpCloud->provisioning_state);
        $this->assertTrue($existingUpCloud->is_active);

        $this->assertSame('deleted', $missingHetzner->provisioning_state);
        $this->assertFalse($missingHetzner->is_active);
        $this->assertSame('provider_deleted', $missingHetzner->last_status);
        $this->assertTrue((bool) ($missingHetzner->provider_metadata_json['nodepilot']['inventory_missing'] ?? false));

        $this->assertSame('deleted', $missingUpCloud->provisioning_state);
        $this->assertFalse($missingUpCloud->is_active);
        $this->assertSame('provider_deleted', $missingUpCloud->last_status);
        $this->assertTrue((bool) ($missingUpCloud->provider_metadata_json['nodepilot']['inventory_missing'] ?? false));
    }
}