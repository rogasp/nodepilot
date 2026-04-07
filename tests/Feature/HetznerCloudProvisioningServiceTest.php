<?php

namespace Tests\Feature;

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
                && $request['ssh_keys'] === ['nodepilot-main'];
        });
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
}