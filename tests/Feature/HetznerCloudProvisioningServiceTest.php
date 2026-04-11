<?php

namespace Tests\Feature;

use App\Domain\Provisioning\ServerAdoptionManager;
use App\Domain\Provisioning\HetznerCloudCatalogService;
use App\Domain\Provisioning\HetznerCloudProjectService;
use App\Domain\Provisioning\Drivers\HetznerCloudProvisioningDriver;
use App\Domain\Provisioning\Exceptions\ProvisioningException;
use App\Domain\Provisioning\ProviderRegistry;
use App\Domain\Provisioning\ProvisioningManager;
use App\Models\ProviderCredential;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HetznerCloudProvisioningServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_registry_resolves_the_hetzner_provisioning_driver(): void
    {
        $driver = app(ProviderRegistry::class)->driver('hetzner_cloud');

        $this->assertInstanceOf(HetznerCloudProvisioningDriver::class, $driver);
        $this->assertContains('create_server', $driver->capabilities());
        $this->assertContains('adopt_existing_server', $driver->capabilities());
    }

    public function test_adoption_manager_can_list_existing_hetzner_servers_and_normalize_the_result(): void
    {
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
            ], 200),
        ]);

        $servers = app(ServerAdoptionManager::class)->listServers('hetzner_cloud');

        $this->assertCount(1, $servers);
        $this->assertSame('hetzner_cloud', $servers[0]->providerKey);
        $this->assertSame('123456', $servers[0]->providerServerId);
        $this->assertSame('existing-web-01', $servers[0]->serverName);
        $this->assertSame('203.0.113.21', $servers[0]->preferredHost);
        $this->assertSame('running', $servers[0]->status);
        $this->assertSame('fsn1', $servers[0]->region);
        $this->assertSame('ubuntu-24.04', $servers[0]->image);
        $this->assertSame('cx22', $servers[0]->instanceType);
    }

    public function test_adoption_manager_can_fetch_an_existing_hetzner_server_for_adoption(): void
    {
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
            'https://api.hetzner.cloud/v1/servers/123456' => Http::response([
                'server' => [
                    'id' => 123456,
                    'name' => 'existing-web-01',
                    'status' => 'running',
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
            ], 200),
        ]);

        $result = app(ServerAdoptionManager::class)->adoptServer('hetzner_cloud', '123456');

        $this->assertSame('hetzner_cloud', $result->providerKey);
        $this->assertSame('123456', $result->providerServerId);
        $this->assertSame('existing-web-01', $result->serverName);
        $this->assertSame('203.0.113.21', $result->preferredHost);
        $this->assertSame('203.0.113.21', $result->publicIpv4);
        $this->assertSame('2001:db8::21', $result->publicIpv6);
        $this->assertSame(['10.0.0.5'], $result->privateNetworks);
        $this->assertSame('fsn1', $result->region);
        $this->assertSame('ubuntu-24.04', $result->image);
        $this->assertSame('cx22', $result->instanceType);
        $this->assertSame('existing', $result->provisioningState);
    }

    public function test_manager_can_provision_a_hetzner_server_and_normalize_the_result(): void
    {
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
            'https://api.hetzner.cloud/v1/servers' => Http::response([
                'server' => [
                    'id' => 987654,
                    'name' => 'np-web-01',
                    'server_type' => ['name' => 'cx22'],
                    'image' => ['name' => 'ubuntu-24.04'],
                    'public_net' => [
                        'ipv4' => ['ip' => '203.0.113.10'],
                        'ipv6' => ['ip' => '2001:db8::10'],
                    ],
                    'private_net' => [
                        ['ip' => '10.0.0.5'],
                    ],
                    'datacenter' => [
                        'location' => ['name' => 'fsn1'],
                    ],
                ],
            ], 201),
        ]);

        $result = app(ProvisioningManager::class)->provisionServer('hetzner_cloud', [
            'name' => 'np-web-01',
            'server_type' => 'cx22',
            'image' => 'ubuntu-24.04',
            'location' => 'fsn1',
            'ssh_user' => 'root',
            'ssh_keys' => ['nodepilot-main'],
            'networks' => [456],
            'labels' => ['managed_by' => 'nodepilot'],
        ]);

        $this->assertSame('hetzner_cloud', $result->providerKey);
        $this->assertSame('987654', $result->providerServerId);
        $this->assertSame('np-web-01', $result->serverName);
        $this->assertSame('203.0.113.10', $result->preferredHost);
        $this->assertSame('203.0.113.10', $result->publicIpv4);
        $this->assertSame('2001:db8::10', $result->publicIpv6);
        $this->assertSame(['10.0.0.5'], $result->privateNetworks);
        $this->assertSame('root', $result->defaultSshUser);
        $this->assertSame('fsn1', $result->region);
        $this->assertSame('ubuntu-24.04', $result->image);
        $this->assertSame('cx22', $result->instanceType);
        $this->assertSame('provisioned', $result->provisioningState);

        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://api.hetzner.cloud/v1/servers'
                && $request->hasHeader('Authorization', 'Bearer hcloud-secret-token')
                && $request['name'] === 'np-web-01'
                && $request['server_type'] === 'cx22'
                && $request['image'] === 'ubuntu-24.04'
                && $request['location'] === 'fsn1'
                && $request['networks'] === [456]
                && $request['ssh_keys'] === ['nodepilot-main'];
        });
    }

    public function test_project_service_reuses_an_existing_matching_ssh_key(): void
    {
        ProviderCredential::create([
            'name' => 'Hetzner Primary',
            'slug' => 'hetzner-primary',
            'provider_key' => 'hetzner_cloud',
            'credential_type' => 'api_token',
            'account_label' => 'Main account',
            'credentials_json' => ['token' => 'hcloud-secret-token'],
            'is_active' => true,
        ]);

        $sshKey = \App\Models\SshKey::create([
            'name' => 'Bootstrap key',
            'slug' => 'bootstrap-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:bootstrap-key',
            'public_key' => 'ssh-ed25519 AAAAC3NzaBootstrap bootstrap@example',
            'private_key_reference' => '/secure/keys/bootstrap-key',
            'storage_driver' => 'system_path',
            'generated_by_system' => false,
            'is_active' => true,
        ]);

        Http::fake([
            'https://api.hetzner.cloud/v1/ssh_keys*' => Http::response([
                'ssh_keys' => [
                    [
                        'id' => 1,
                        'name' => 'some-existing-key',
                        'fingerprint' => 'SHA256:bootstrap-key',
                        'public_key' => 'ssh-ed25519 AAAAC3NzaBootstrap bootstrap@example',
                    ],
                ],
                'meta' => [
                    'pagination' => [
                        'next_page' => null,
                    ],
                ],
            ], 200),
        ]);

        $remoteKey = app(HetznerCloudProjectService::class)->ensureSshKeyExists($sshKey);

        $this->assertSame('some-existing-key', $remoteKey['name']);

        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => str_starts_with($request->url(), 'https://api.hetzner.cloud/v1/ssh_keys') && $request->method() === 'GET');
    }

    public function test_project_service_reuses_an_existing_key_even_when_the_public_key_comment_differs(): void
    {
        ProviderCredential::create([
            'name' => 'Hetzner Primary',
            'slug' => 'hetzner-primary',
            'provider_key' => 'hetzner_cloud',
            'credential_type' => 'api_token',
            'account_label' => 'Main account',
            'credentials_json' => ['token' => 'hcloud-secret-token'],
            'is_active' => true,
        ]);

        $sshKey = \App\Models\SshKey::create([
            'name' => 'Bootstrap key',
            'slug' => 'bootstrap-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:bootstrap-key',
            'public_key' => 'ssh-ed25519 AAAAC3NzaBootstrap local-comment@example',
            'private_key_reference' => '/secure/keys/bootstrap-key',
            'storage_driver' => 'system_path',
            'generated_by_system' => false,
            'is_active' => true,
        ]);

        Http::fake([
            'https://api.hetzner.cloud/v1/ssh_keys*' => Http::response([
                'ssh_keys' => [
                    [
                        'id' => 1,
                        'name' => 'some-existing-key',
                        'fingerprint' => 'SHA256:other-format',
                        'public_key' => 'ssh-ed25519 AAAAC3NzaBootstrap remote-comment@example',
                    ],
                ],
                'meta' => [
                    'pagination' => [
                        'next_page' => null,
                    ],
                ],
            ], 200),
        ]);

        $remoteKey = app(HetznerCloudProjectService::class)->ensureSshKeyExists($sshKey);

        $this->assertSame('some-existing-key', $remoteKey['name']);

        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => str_starts_with($request->url(), 'https://api.hetzner.cloud/v1/ssh_keys') && $request->method() === 'GET');
    }

    public function test_project_service_creates_a_missing_ssh_key_from_the_nodepilot_public_key(): void
    {
        ProviderCredential::create([
            'name' => 'Hetzner Primary',
            'slug' => 'hetzner-primary',
            'provider_key' => 'hetzner_cloud',
            'credential_type' => 'api_token',
            'account_label' => 'Main account',
            'credentials_json' => ['token' => 'hcloud-secret-token'],
            'is_active' => true,
        ]);

        $sshKey = \App\Models\SshKey::create([
            'name' => 'Bootstrap key',
            'slug' => 'bootstrap-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:bootstrap-key',
            'public_key' => 'ssh-ed25519 AAAAC3NzaBootstrap bootstrap@example',
            'private_key_reference' => '/secure/keys/bootstrap-key',
            'storage_driver' => 'system_path',
            'generated_by_system' => false,
            'is_active' => true,
        ]);

        Http::fake([
            'https://api.hetzner.cloud/v1/ssh_keys*' => function ($request) {
                if ($request->method() === 'GET') {
                    return Http::response([
                        'ssh_keys' => [],
                        'meta' => [
                            'pagination' => [
                                'next_page' => null,
                            ],
                        ],
                    ], 200);
                }

                return Http::response([
                    'ssh_key' => [
                        'id' => 55,
                        'name' => 'nodepilot-bootstrap-key',
                        'fingerprint' => 'SHA256:bootstrap-key',
                    ],
                ], 201);
            },
        ]);

        $remoteKey = app(HetznerCloudProjectService::class)->ensureSshKeyExists($sshKey);

        $this->assertSame('nodepilot-bootstrap-key', $remoteKey['name']);

        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.hetzner.cloud/v1/ssh_keys' && $request->method() === 'POST' && $request['name'] === 'nodepilot-bootstrap-key' && $request['public_key'] === 'ssh-ed25519 AAAAC3NzaBootstrap bootstrap@example');
    }

    public function test_project_service_can_sync_labels_on_an_existing_server(): void
    {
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
            'https://api.hetzner.cloud/v1/servers/123456' => Http::response([
                'server' => [
                    'id' => 123456,
                    'name' => 'existing-web-01',
                    'labels' => [
                        'team' => 'ops',
                        'managed-by' => 'nodepilot',
                    ],
                ],
            ], 200),
        ]);

        $server = app(HetznerCloudProjectService::class)->syncServerLabels('123456', [
            'team' => 'ops',
            'managed-by' => 'nodepilot',
        ]);

        $this->assertSame('existing-web-01', $server['name']);
        $this->assertSame('nodepilot', $server['labels']['managed-by'] ?? null);

        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.hetzner.cloud/v1/servers/123456'
            && $request->method() === 'PUT'
            && $request['labels'] === [
                'team' => 'ops',
                'managed-by' => 'nodepilot',
            ]);
    }

    public function test_project_service_can_delete_an_existing_server(): void
    {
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
            'https://api.hetzner.cloud/v1/servers/123456' => Http::response([], 204),
        ]);

        app(HetznerCloudProjectService::class)->deleteServer('123456');

        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.hetzner.cloud/v1/servers/123456'
            && $request->method() === 'DELETE');
    }

    public function test_project_service_can_request_start_stop_and_restart_for_an_existing_server(): void
    {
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
            'https://api.hetzner.cloud/v1/servers/123456/actions/poweron' => Http::response(['action' => ['id' => 1]], 201),
            'https://api.hetzner.cloud/v1/servers/123456/actions/shutdown' => Http::response(['action' => ['id' => 2]], 201),
            'https://api.hetzner.cloud/v1/servers/123456/actions/reboot' => Http::response(['action' => ['id' => 3]], 201),
        ]);

        $service = app(HetznerCloudProjectService::class);

        $service->startServer('123456');
        $service->stopServer('123456');
        $service->restartServer('123456');

        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.hetzner.cloud/v1/servers/123456/actions/poweron'
            && $request->method() === 'POST');
        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.hetzner.cloud/v1/servers/123456/actions/shutdown'
            && $request->method() === 'POST');
        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.hetzner.cloud/v1/servers/123456/actions/reboot'
            && $request->method() === 'POST');
    }

    public function test_project_service_can_clear_only_nodepilot_labels_from_an_existing_server(): void
    {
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
            'https://api.hetzner.cloud/v1/servers/123456' => function ($request) {
                if ($request->method() === 'GET') {
                    return Http::response([
                        'server' => [
                            'id' => 123456,
                            'name' => 'existing-web-01',
                            'labels' => [
                                'team' => 'ops',
                                'managed-by' => 'nodepilot',
                                'nodepilot-slug' => 'existing-web-01',
                                'nodepilot-environment' => 'prod',
                            ],
                        ],
                    ], 200);
                }

                return Http::response([
                    'server' => [
                        'id' => 123456,
                        'name' => 'existing-web-01',
                        'labels' => [
                            'team' => 'ops',
                        ],
                    ],
                ], 200);
            },
        ]);

        $server = app(HetznerCloudProjectService::class)->clearNodepilotLabels('123456');

        $this->assertSame('existing-web-01', $server['name']);
        $this->assertSame(['team' => 'ops'], $server['labels']);

        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.hetzner.cloud/v1/servers/123456'
            && $request->method() === 'PUT'
            && $request['labels'] === [
                'team' => 'ops',
            ]);
    }

    public function test_project_service_sends_an_empty_object_when_clearing_the_last_nodepilot_labels(): void
    {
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
            'https://api.hetzner.cloud/v1/servers/123456' => function ($request) {
                if ($request->method() === 'GET') {
                    return Http::response([
                        'server' => [
                            'id' => 123456,
                            'name' => 'existing-web-01',
                            'labels' => [
                                'managed-by' => 'nodepilot',
                                'nodepilot-slug' => 'existing-web-01',
                                'nodepilot-environment' => 'prod',
                            ],
                        ],
                    ], 200);
                }

                return Http::response('', 200);
            },
        ]);

        app(HetznerCloudProjectService::class)->clearNodepilotLabels('123456');

        Http::assertSent(function ($request): bool {
            if ($request->url() !== 'https://api.hetzner.cloud/v1/servers/123456' || $request->method() !== 'PUT') {
                return false;
            }

            return trim($request->body()) === '{"labels":{}}';
        });
    }

    public function test_project_service_surfaces_a_clear_message_when_label_cleanup_returns_non_json_error(): void
    {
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
            'https://api.hetzner.cloud/v1/servers/123456' => Http::response('upstream exploded', 500),
        ]);

        $this->expectException(ProvisioningException::class);
        $this->expectExceptionMessage('Hetzner server label sync failed with HTTP 500. Response body: upstream exploded');

        app(HetznerCloudProjectService::class)->syncServerLabels('123456', [
            'team' => 'ops',
        ]);
    }

    public function test_project_service_accepts_successful_label_sync_without_a_json_payload(): void
    {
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
            'https://api.hetzner.cloud/v1/servers/123456' => Http::response('', 200),
        ]);

        $server = app(HetznerCloudProjectService::class)->syncServerLabels('123456', [
            'team' => 'ops',
        ]);

        $this->assertSame('123456', $server['id']);
        $this->assertSame(['team' => 'ops'], $server['labels']);
    }

    public function test_project_service_treats_uniqueness_conflict_as_success_when_a_refetch_finds_the_same_key(): void
    {
        ProviderCredential::create([
            'name' => 'Hetzner Primary',
            'slug' => 'hetzner-primary',
            'provider_key' => 'hetzner_cloud',
            'credential_type' => 'api_token',
            'account_label' => 'Main account',
            'credentials_json' => ['token' => 'hcloud-secret-token'],
            'is_active' => true,
        ]);

        $sshKey = \App\Models\SshKey::create([
            'name' => 'Bootstrap key',
            'slug' => 'bootstrap-key',
            'algorithm' => 'ed25519',
            'fingerprint' => 'SHA256:bootstrap-key',
            'public_key' => 'ssh-ed25519 AAAAC3NzaBootstrap bootstrap@example',
            'private_key_reference' => '/secure/keys/bootstrap-key',
            'storage_driver' => 'system_path',
            'generated_by_system' => false,
            'is_active' => true,
        ]);

        $getCalls = 0;

        Http::fake([
            'https://api.hetzner.cloud/v1/ssh_keys*' => function ($request) use (&$getCalls) {
                if ($request->method() === 'GET') {
                    $getCalls++;

                    return Http::response([
                        'ssh_keys' => $getCalls === 1
                            ? []
                            : [
                                [
                                    'id' => 55,
                                    'name' => 'nodepilot-bootstrap-key',
                                    'fingerprint' => 'SHA256:bootstrap-key',
                                    'public_key' => 'ssh-ed25519 AAAAC3NzaBootstrap bootstrap@example',
                                ],
                            ],
                        'meta' => [
                            'pagination' => [
                                'next_page' => null,
                            ],
                        ],
                    ], 200);
                }

                return Http::response([
                    'error' => [
                        'message' => 'SSH key not unique',
                    ],
                ], 400);
            },
        ]);

        $remoteKey = app(HetznerCloudProjectService::class)->ensureSshKeyExists($sshKey);

        $this->assertSame('nodepilot-bootstrap-key', $remoteKey['name']);

        Http::assertSentCount(3);
    }

    public function test_catalog_lists_existing_private_networks(): void
    {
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
            'https://api.hetzner.cloud/v1/networks*' => Http::response([
                'networks' => [
                    [
                        'id' => 456,
                        'name' => 'core-eu',
                        'ip_range' => '10.0.0.0/16',
                        'network_zone' => 'eu-central',
                        'subnets' => [
                            ['type' => 'cloud', 'network_zone' => 'eu-central'],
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

        $this->assertSame([
            [
                'id' => 456,
                'name' => 'core-eu',
                'ip_range' => '10.0.0.0/16',
                'network_zone' => 'eu-central',
                'subnets' => [
                    ['type' => 'cloud', 'network_zone' => 'eu-central'],
                ],
            ],
        ], app(HetznerCloudCatalogService::class)->networks());
    }

    public function test_manager_requires_an_active_hetzner_credential(): void
    {
        $this->expectException(ProvisioningException::class);
        $this->expectExceptionMessage('No active provider credential is configured for [hetzner_cloud].');

        app(ProvisioningManager::class)->provisionServer('hetzner_cloud', [
            'name' => 'np-web-01',
            'server_type' => 'cx22',
            'image' => 'ubuntu-24.04',
            'location' => 'fsn1',
        ]);
    }

    public function test_manager_surfaces_a_clear_hetzner_api_failure(): void
    {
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
            'https://api.hetzner.cloud/v1/servers' => Http::response([
                'error' => [
                    'message' => 'server type unavailable in the selected location',
                ],
            ], 422),
        ]);

        $this->expectException(ProvisioningException::class);
        $this->expectExceptionMessage('Hetzner Cloud provisioning failed: server type unavailable in the selected location');

        app(ProvisioningManager::class)->provisionServer('hetzner_cloud', [
            'name' => 'np-web-01',
            'server_type' => 'cx22',
            'image' => 'ubuntu-24.04',
            'location' => 'fsn1',
        ]);
    }

    public function test_catalog_groups_server_types_by_cpu_type_category_and_architecture(): void
    {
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
            'https://api.hetzner.cloud/v1/server_types*' => Http::response([
                'server_types' => [
                    [
                        'name' => 'cpx11',
                        'description' => 'CPX 11',
                        'cores' => 2,
                        'memory' => 2,
                        'disk' => 40,
                        'cpu_type' => 'shared',
                        'category' => 'cost_optimized',
                        'architecture' => 'x86',
                        'storage_type' => 'local',
                        'prices' => [
                            [
                                'location' => 'fsn1',
                                'included_traffic' => 21990232555520,
                                'price_hourly' => ['gross' => '0.0110000000000000'],
                                'price_monthly' => ['gross' => '6.8625000000000000'],
                            ],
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

        $catalog = app(HetznerCloudCatalogService::class);

        $this->assertSame([
            'Shared resources / Cost-optimized / x86 (Intel/AMD)' => [
                'cpx11' => 'CPX11 | 2 vCPU | 2 GB RAM | 40 GB SSD | EUR 6.86/mo (FSN1)',
            ],
        ], $catalog->serverTypeOptions());

        $row = $catalog->serverTypeRow($catalog->serverTypes()[0]);

        $this->assertSame('Shared resources', $row['cpu_type_label']);
        $this->assertSame('cpu_optimized', $row['category']);
        $this->assertSame('Cost-optimized', $row['category_label']);
        $this->assertSame('x86 (Intel/AMD)', $row['architecture_label']);
        $this->assertSame(2, $row['cores']);
        $this->assertSame(2.0, $row['memory_gb']);
        $this->assertSame(40, $row['disk_gb']);
        $this->assertSame(20.0, $row['traffic_tb']);
        $this->assertSame(0.011, $row['price_hourly_gross']);
        $this->assertSame(6.8625, $row['price_monthly_gross']);

        $this->assertStringContainsString('2 vCPU | 2 GB RAM | 40 GB SSD | Local storage', $catalog->serverTypeDetails('cpx11'));
        $this->assertStringContainsString('Traffic included: 20 TB', $catalog->serverTypeDetails('cpx11'));
        $this->assertStringContainsString('Lowest current price (FSN1): EUR 0.01/h | EUR 6.86/mo gross', $catalog->serverTypeDetails('cpx11'));
    }
}