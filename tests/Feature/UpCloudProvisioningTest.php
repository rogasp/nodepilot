<?php

namespace Tests\Feature;

use App\Domain\Provisioning\Drivers\UpCloudProvisioningDriver;
use App\Domain\Provisioning\ProviderRegistry;
use App\Domain\Provisioning\ProvisioningManager;
use App\Domain\Provisioning\UpCloudCatalogService;
use App\Domain\Provisioning\UpCloudProjectService;
use App\Filament\Resources\Servers\Pages\ProvisionUpcloudServer;
use App\Models\ProviderCredential;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use Tests\TestCase;

class UpCloudProvisioningTest extends TestCase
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
        URL::forceRootUrl(null);

        parent::tearDown();
    }

    protected function signInToPanel(User $user): void
    {
        $this->actingAs($user);
        Filament::auth()->login($user);
    }

    public function test_registry_resolves_the_upcloud_provisioning_driver(): void
    {
        $driver = app(ProviderRegistry::class)->driver('upcloud');

        $this->assertInstanceOf(UpCloudProvisioningDriver::class, $driver);
        $this->assertContains('create_server', $driver->capabilities());
        $this->assertContains('delete_server', $driver->capabilities());
    }

    public function test_manager_can_provision_an_upcloud_server_and_normalize_the_result(): void
    {
        ProviderCredential::create([
            'name' => 'UpCloud Primary',
            'slug' => 'upcloud-primary',
            'provider_key' => 'upcloud',
            'credential_type' => 'api_token',
            'account_label' => 'Main account',
            'credentials_json' => ['token' => 'upcloud-secret-token'],
            'is_active' => true,
        ]);

        Http::fake([
            'https://api.upcloud.com/1.3/server' => Http::response([
                'server' => [
                    'uuid' => '00c78863-db86-44ea-af70-d6edc4d162bf',
                    'title' => 'np-web-01',
                    'hostname' => 'np-web-01',
                    'plan' => '1xCPU-2GB',
                    'state' => 'maintenance',
                    'zone' => 'fi-hel1',
                    'labels' => [
                        'label' => [
                            ['key' => 'managed-by', 'value' => 'nodepilot'],
                            ['key' => 'nodepilot-slug', 'value' => 'np-web-01'],
                        ],
                    ],
                    'ip_addresses' => [
                        'ip_address' => [
                            ['access' => 'utility', 'address' => '10.0.0.2', 'family' => 'IPv4'],
                            ['access' => 'public', 'address' => '203.0.113.10', 'family' => 'IPv4'],
                            ['access' => 'public', 'address' => '2001:db8::10', 'family' => 'IPv6'],
                        ],
                    ],
                    'networking' => [
                        'interfaces' => [
                            'interface' => [
                                [
                                    'type' => 'public',
                                    'ip_addresses' => [
                                        'ip_address' => [
                                            ['address' => '203.0.113.10', 'family' => 'IPv4'],
                                        ],
                                    ],
                                ],
                                [
                                    'type' => 'utility',
                                    'ip_addresses' => [
                                        'ip_address' => [
                                            ['address' => '10.0.0.2', 'family' => 'IPv4'],
                                        ],
                                    ],
                                ],
                                [
                                    'type' => 'public',
                                    'ip_addresses' => [
                                        'ip_address' => [
                                            ['address' => '2001:db8::10', 'family' => 'IPv6'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ], 202),
        ]);

        $result = app(ProvisioningManager::class)->provisionServer('upcloud', [
            'name' => 'np-web-01',
            'hostname' => 'np-web-01',
            'zone' => 'fi-hel1',
            'zone_label' => 'Helsinki (FI-HEL1)',
            'plan' => '1xCPU-2GB',
            'template' => '01000000-0000-4000-8000-000030220200',
            'image_name' => 'Ubuntu Server 22.04 LTS (Jammy Jellyfish)',
            'image_description' => 'Ubuntu Server 22.04 LTS (Jammy Jellyfish)',
            'ssh_user' => 'root',
            'ssh_public_keys' => ['ssh-ed25519 AAAAC3NzaUpcloud upcloud@example'],
            'labels' => [
                ['key' => 'managed-by', 'value' => 'nodepilot'],
                ['key' => 'nodepilot-slug', 'value' => 'np-web-01'],
            ],
        ]);

        $this->assertSame('upcloud', $result->providerKey);
        $this->assertSame('00c78863-db86-44ea-af70-d6edc4d162bf', $result->providerServerId);
        $this->assertSame('np-web-01', $result->serverName);
        $this->assertSame('203.0.113.10', $result->preferredHost);
        $this->assertSame('203.0.113.10', $result->publicIpv4);
        $this->assertSame('2001:db8::10', $result->publicIpv6);
        $this->assertSame([], $result->privateNetworks);
        $this->assertSame('root', $result->defaultSshUser);
        $this->assertSame('fi-hel1', $result->region);
        $this->assertSame('Ubuntu Server 22.04 LTS (Jammy Jellyfish)', $result->image);
        $this->assertSame('1xCPU-2GB', $result->instanceType);
        $this->assertSame('provisioned', $result->provisioningState);
        $this->assertSame('203.0.113.10', $result->providerMetadata['nodepilot']['public_ipv4'] ?? null);
        $this->assertSame('Ubuntu Server 22.04 LTS (Jammy Jellyfish)', $result->providerMetadata['nodepilot']['image_name'] ?? null);

        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://api.upcloud.com/1.3/server'
                && $request->hasHeader('Authorization', 'Bearer upcloud-secret-token')
                && $request['server']['zone'] === 'fi-hel1'
                && $request['server']['plan'] === '1xCPU-2GB'
                && $request['server']['storage_devices']['storage_device'][0]['storage'] === '01000000-0000-4000-8000-000030220200'
                && $request['server']['login_user']['ssh_keys']['ssh_key'] === ['ssh-ed25519 AAAAC3NzaUpcloud upcloud@example'];
        });
    }

    public function test_upcloud_project_service_stops_before_deleting_and_can_clear_nodepilot_labels(): void
    {
        ProviderCredential::create([
            'name' => 'UpCloud Primary',
            'slug' => 'upcloud-primary',
            'provider_key' => 'upcloud',
            'credential_type' => 'api_token',
            'account_label' => 'Main account',
            'credentials_json' => ['token' => 'upcloud-secret-token'],
            'is_active' => true,
        ]);

        $serverLookups = 0;

        Http::fake(function (Request $request) use (&$serverLookups) {
            if ($request->method() === 'GET' && $request->url() === 'https://api.upcloud.com/1.3/server/00c78863-db86-44ea-af70-d6edc4d162bf') {
                $serverLookups++;

                return match ($serverLookups) {
                    1 => Http::response([
                        'server' => [
                            'uuid' => '00c78863-db86-44ea-af70-d6edc4d162bf',
                            'state' => 'started',
                            'storage_devices' => [
                                'storage_device' => [
                                    ['title' => 'Ubuntu Server 24.04 LTS'],
                                ],
                            ],
                            'labels' => [
                                'label' => [
                                    ['key' => 'managed-by', 'value' => 'nodepilot'],
                                    ['key' => 'nodepilot-slug', 'value' => 'edge-01'],
                                    ['key' => 'team', 'value' => 'platform'],
                                ],
                            ],
                        ],
                    ], 200),
                    2 => Http::response([
                        'server' => [
                            'uuid' => '00c78863-db86-44ea-af70-d6edc4d162bf',
                            'state' => 'started',
                        ],
                    ], 200),
                    3 => Http::response([
                        'server' => [
                            'uuid' => '00c78863-db86-44ea-af70-d6edc4d162bf',
                            'state' => 'stopped',
                        ],
                    ], 200),
                    default => Http::response([
                        'server' => [
                            'uuid' => '00c78863-db86-44ea-af70-d6edc4d162bf',
                            'state' => 'started',
                            'storage_devices' => [
                                'storage_device' => [
                                    ['title' => 'Ubuntu Server 24.04 LTS'],
                                ],
                            ],
                            'labels' => [
                                'label' => [
                                    ['key' => 'managed-by', 'value' => 'nodepilot'],
                                    ['key' => 'nodepilot-slug', 'value' => 'edge-01'],
                                    ['key' => 'team', 'value' => 'platform'],
                                ],
                            ],
                        ],
                    ], 200),
                };
            }

            if ($request->method() === 'POST' && $request->url() === 'https://api.upcloud.com/1.3/server/00c78863-db86-44ea-af70-d6edc4d162bf/stop') {
                return Http::response([
                    'server' => [
                        'uuid' => '00c78863-db86-44ea-af70-d6edc4d162bf',
                        'state' => 'started',
                    ],
                ], 200);
            }

            if ($request->method() === 'DELETE' && $request->url() === 'https://api.upcloud.com/1.3/server/00c78863-db86-44ea-af70-d6edc4d162bf?storages=1&backups=delete') {
                return Http::response([], 204);
            }

            if ($request->method() === 'PUT' && $request->url() === 'https://api.upcloud.com/1.3/server/00c78863-db86-44ea-af70-d6edc4d162bf') {
                return Http::response([
                    'server' => [
                        'uuid' => '00c78863-db86-44ea-af70-d6edc4d162bf',
                        'labels' => [
                            'label' => [
                                ['key' => 'team', 'value' => 'platform'],
                            ],
                        ],
                    ],
                ], 202);
            }

            return Http::response([], 404);
        });

        $project = app(UpCloudProjectService::class);

        $project->deleteServer('00c78863-db86-44ea-af70-d6edc4d162bf');
        $server = $project->clearNodepilotLabels('00c78863-db86-44ea-af70-d6edc4d162bf');

        $this->assertSame('00c78863-db86-44ea-af70-d6edc4d162bf', $server['uuid'] ?? null);
        $this->assertSame('team', $server['labels']['label'][0]['key'] ?? null);
        $this->assertSame('Ubuntu Server 24.04 LTS', $server['nodepilot']['image_name'] ?? null);

        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://api.upcloud.com/1.3/server/00c78863-db86-44ea-af70-d6edc4d162bf/stop';
        });

        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://api.upcloud.com/1.3/server/00c78863-db86-44ea-af70-d6edc4d162bf?storages=1&backups=delete';
        });

        Http::assertSent(function ($request): bool {
            return $request->method() === 'PUT'
                && $request->url() === 'https://api.upcloud.com/1.3/server/00c78863-db86-44ea-af70-d6edc4d162bf'
                && $request['server']['labels']['label'] === [
                    ['key' => 'team', 'value' => 'platform'],
                ];
        });
    }

    public function test_upcloud_project_service_waits_for_a_server_that_is_already_shutting_down_before_deleting(): void
    {
        ProviderCredential::create([
            'name' => 'UpCloud Primary',
            'slug' => 'upcloud-primary',
            'provider_key' => 'upcloud',
            'credential_type' => 'api_token',
            'account_label' => 'Main account',
            'credentials_json' => ['token' => 'upcloud-secret-token'],
            'is_active' => true,
        ]);

        config()->set('services.upcloud.delete_wait_timeout', 1);

        $serverLookups = 0;

        Http::fake(function (Request $request) use (&$serverLookups) {
            if ($request->method() === 'GET' && $request->url() === 'https://api.upcloud.com/1.3/server/00c78863-db86-44ea-af70-d6edc4d162bf') {
                $serverLookups++;

                return match ($serverLookups) {
                    1 => Http::response([
                        'server' => [
                            'uuid' => '00c78863-db86-44ea-af70-d6edc4d162bf',
                            'state' => 'maintenance',
                        ],
                    ], 200),
                    2 => Http::response([
                        'server' => [
                            'uuid' => '00c78863-db86-44ea-af70-d6edc4d162bf',
                            'state' => 'stopped',
                        ],
                    ], 200),
                    default => Http::response([], 404),
                };
            }

            if ($request->method() === 'DELETE' && $request->url() === 'https://api.upcloud.com/1.3/server/00c78863-db86-44ea-af70-d6edc4d162bf?storages=1&backups=delete') {
                return Http::response([], 204);
            }

            return Http::response([], 404);
        });

        app(UpCloudProjectService::class)->deleteServer('00c78863-db86-44ea-af70-d6edc4d162bf');

        Http::assertNotSent(function (Request $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://api.upcloud.com/1.3/server/00c78863-db86-44ea-af70-d6edc4d162bf/stop';
        });

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'DELETE'
                && $request->url() === 'https://api.upcloud.com/1.3/server/00c78863-db86-44ea-af70-d6edc4d162bf?storages=1&backups=delete';
        });
    }

    public function test_upcloud_project_service_normalizes_metadata_when_fetching_a_server_directly(): void
    {
        ProviderCredential::create([
            'name' => 'UpCloud Primary',
            'slug' => 'upcloud-primary',
            'provider_key' => 'upcloud',
            'credential_type' => 'api_token',
            'account_label' => 'Main account',
            'credentials_json' => ['token' => 'upcloud-secret-token'],
            'is_active' => true,
        ]);

        Http::fake([
            'https://api.upcloud.com/1.3/server/00c78863-db86-44ea-af70-d6edc4d162bf' => Http::response([
                'server' => [
                    'uuid' => '00c78863-db86-44ea-af70-d6edc4d162bf',
                    'title' => 'np-edge-01',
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
                            ['access' => 'public', 'address' => '198.51.100.50', 'family' => 'IPv4'],
                            ['access' => 'public', 'address' => '2001:db8::50', 'family' => 'IPv6'],
                        ],
                    ],
                    'storage_devices' => [
                        'storage_device' => [
                            ['title' => 'Ubuntu Server 24.04 LTS'],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $metadata = app(UpCloudProjectService::class)->fetchServerMetadata('00c78863-db86-44ea-af70-d6edc4d162bf');

        $this->assertSame('198.51.100.50', $metadata['nodepilot']['public_ipv4'] ?? null);
        $this->assertSame('2001:db8::50', $metadata['nodepilot']['public_ipv6'] ?? null);
        $this->assertSame('se-sto1', $metadata['nodepilot']['location_code'] ?? null);
        $this->assertSame('nodepilot', $metadata['nodepilot']['labels']['managed-by'] ?? null);
        $this->assertSame('Ubuntu Server 24.04 LTS', $metadata['nodepilot']['image_name'] ?? null);
    }

    public function test_upcloud_project_service_can_request_start_stop_and_restart_for_an_existing_server(): void
    {
        ProviderCredential::create([
            'name' => 'UpCloud Primary',
            'slug' => 'upcloud-primary',
            'provider_key' => 'upcloud',
            'credential_type' => 'api_token',
            'account_label' => 'Main account',
            'credentials_json' => ['token' => 'upcloud-secret-token'],
            'is_active' => true,
        ]);

        Http::fake([
            'https://api.upcloud.com/1.3/server/00c78863-db86-44ea-af70-d6edc4d162bf/start' => Http::response([
                'server' => [
                    'uuid' => '00c78863-db86-44ea-af70-d6edc4d162bf',
                    'state' => 'started',
                ],
            ], 200),
            'https://api.upcloud.com/1.3/server/00c78863-db86-44ea-af70-d6edc4d162bf/stop' => Http::response([
                'server' => [
                    'uuid' => '00c78863-db86-44ea-af70-d6edc4d162bf',
                    'state' => 'started',
                ],
            ], 200),
            'https://api.upcloud.com/1.3/server/00c78863-db86-44ea-af70-d6edc4d162bf/restart' => Http::response([
                'server' => [
                    'uuid' => '00c78863-db86-44ea-af70-d6edc4d162bf',
                    'state' => 'started',
                ],
            ], 200),
        ]);

        $service = app(UpCloudProjectService::class);

        $service->startServer('00c78863-db86-44ea-af70-d6edc4d162bf');
        $service->stopServer('00c78863-db86-44ea-af70-d6edc4d162bf');
        $service->restartServer('00c78863-db86-44ea-af70-d6edc4d162bf');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.upcloud.com/1.3/server/00c78863-db86-44ea-af70-d6edc4d162bf/start'
            && $request['server']['start_type'] === 'async');
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.upcloud.com/1.3/server/00c78863-db86-44ea-af70-d6edc4d162bf/stop'
            && $request['stop_server'] === [
                'stop_type' => 'soft',
                'timeout' => '60',
            ]);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.upcloud.com/1.3/server/00c78863-db86-44ea-af70-d6edc4d162bf/restart'
            && $request['restart_server'] === [
                'stop_type' => 'soft',
                'timeout' => '60',
                'timeout_action' => 'ignore',
            ]);
    }

    public function test_upcloud_driver_list_servers_fetches_details_for_each_listed_server(): void
    {
        ProviderCredential::create([
            'name' => 'UpCloud Primary',
            'slug' => 'upcloud-primary',
            'provider_key' => 'upcloud',
            'credential_type' => 'api_token',
            'account_label' => 'Main account',
            'credentials_json' => ['token' => 'upcloud-secret-token'],
            'is_active' => true,
        ]);

        Http::fake(function (Request $request) {
            if ($request->method() === 'GET' && $request->url() === 'https://api.upcloud.com/1.3/server') {
                return Http::response([
                    'servers' => [
                        'server' => [
                            [
                                'uuid' => '00c78863-db86-44ea-af70-d6edc4d162bf',
                                'title' => 'np-edge-01',
                                'state' => 'started',
                                'zone' => 'se-sto1',
                                'plan' => '1xCPU-2GB',
                            ],
                        ],
                    ],
                ], 200);
            }

            if ($request->method() === 'GET' && $request->url() === 'https://api.upcloud.com/1.3/server/00c78863-db86-44ea-af70-d6edc4d162bf') {
                return Http::response([
                    'server' => [
                        'uuid' => '00c78863-db86-44ea-af70-d6edc4d162bf',
                        'title' => 'np-edge-01',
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
                                ['access' => 'public', 'address' => '198.51.100.50', 'family' => 'IPv4'],
                                ['access' => 'public', 'address' => '2001:db8::50', 'family' => 'IPv6'],
                            ],
                        ],
                    ],
                ], 200);
            }

            return Http::response([], 404);
        });

        $servers = app(UpCloudProvisioningDriver::class)->listServers();

        $this->assertCount(1, $servers);
        $this->assertSame('198.51.100.50', $servers[0]->preferredHost);
        $this->assertSame('198.51.100.50', $servers[0]->publicIpv4);
        $this->assertSame('2001:db8::50', $servers[0]->publicIpv6);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://api.upcloud.com/1.3/server/00c78863-db86-44ea-af70-d6edc4d162bf');
    }

    public function test_admin_can_access_the_upcloud_provisioning_page(): void
    {
        $admin = User::factory()->admin()->create();

        $catalog = \Mockery::mock(UpCloudCatalogService::class);
        $catalog->shouldReceive('zoneOptions')->zeroOrMoreTimes()->andReturn([
            'fi-hel1' => 'Helsinki (FI-HEL1)',
        ]);
        $catalog->shouldReceive('plans')->zeroOrMoreTimes()->andReturn([
            [
                'name' => '1xCPU-2GB',
                'core_number' => 1,
                'memory_amount' => 2048,
                'storage_size' => 25,
                'storage_tier' => 'maxiops',
            ],
            [
                'name' => '4xCPU-8GB',
                'core_number' => 4,
                'memory_amount' => 8192,
                'storage_size' => 80,
                'storage_tier' => 'maxiops',
            ],
        ]);
        $catalog->shouldReceive('planOptions')->zeroOrMoreTimes()->andReturn([
            '1xCPU-2GB' => '1xCPU-2GB | 1 vCPU | 2 GB RAM | 25 GB disk',
            '4xCPU-8GB' => '4xCPU-8GB | 4 vCPU | 8 GB RAM | 80 GB disk',
        ]);
        $catalog->shouldReceive('templateOptions')->zeroOrMoreTimes()->andReturn([
            '01000000-0000-4000-8000-000030220200' => 'Ubuntu Server 22.04 LTS (Jammy Jellyfish) [cloud-init]',
        ]);
        $catalog->shouldReceive('preferredTemplateUuid')->zeroOrMoreTimes()->andReturn('01000000-0000-4000-8000-000030220200');
        $catalog->shouldReceive('templates')->zeroOrMoreTimes()->andReturn([
            [
                'uuid' => '01000000-0000-4000-8000-000030220200',
                'title' => 'Ubuntu Server 22.04 LTS (Jammy Jellyfish)',
                'template_type' => 'cloud-init',
            ],
        ]);
        $this->app->instance(UpCloudCatalogService::class, $catalog);

        $this->signInToPanel($admin);

        Livewire::test(ProvisionUpcloudServer::class)
            ->assertStatus(200)
            ->assertSee('Location')
            ->assertSee('Plan family')
            ->assertSee('Server type')
            ->assertSee('Operating system')
            ->assertSee('Helsinki')
            ->assertSee('Developer')
            ->assertSee('General purpose')
            ->assertSee('1xCPU-2GB')
            ->assertSee('Ubuntu Server 22.04 LTS')
            ->assertSee('SSH access')
            ->assertSee('Nodepilot inventory');
    }
}
