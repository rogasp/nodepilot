<?php

namespace Tests\Feature;

use App\Domain\Provisioning\ProviderCatalog;
use App\Domain\Provisioning\ProviderDriver;
use App\Domain\Provisioning\ProviderRegistry;
use App\Domain\Provisioning\ProvisionedServerData;
use App\Domain\Provisioning\ProvisioningManager;
use App\Domain\Provisioning\Exceptions\ProvisioningException;
use Tests\TestCase;

class ProvisioningFoundationTest extends TestCase
{
    public function test_provisioning_manager_can_be_resolved_from_the_container(): void
    {
        $manager = app(ProvisioningManager::class);

        $this->assertInstanceOf(ProvisioningManager::class, $manager);
        $this->assertSame(
            app(ProviderCatalog::class)->capabilities('hetzner_cloud'),
            $manager->capabilities('hetzner_cloud'),
        );
    }

    public function test_provisioning_manager_returns_capabilities_from_the_provider_catalog(): void
    {
        $manager = new ProvisioningManager(
            new ProviderRegistry([]),
            app(ProviderCatalog::class),
        );

        $this->assertSame(
            app(ProviderCatalog::class)->capabilities('contabo'),
            $manager->capabilities('contabo'),
        );
    }

    public function test_provisioning_manager_still_uses_the_registry_for_server_creation(): void
    {
        $manager = new ProvisioningManager(
            new ProviderRegistry([
                new class implements ProviderDriver {
                    public function key(): string
                    {
                        return 'hetzner_cloud';
                    }

                    public function capabilities(): array
                    {
                        return ['ignored-by-this-test'];
                    }

                    public function createServer(array $input): ProvisionedServerData
                    {
                        return new ProvisionedServerData(
                            providerKey: 'hetzner_cloud',
                            providerServerId: 'srv-123',
                            serverName: (string) $input['name'],
                            preferredHost: '203.0.113.10',
                            publicIpv4: '203.0.113.10',
                            publicIpv6: null,
                            privateNetworks: [],
                            defaultSshUser: 'root',
                            region: 'fsn1',
                            image: 'debian-13',
                            instanceType: 'cx22',
                            provisioningState: 'provisioned',
                            providerMetadata: ['id' => 'srv-123'],
                        );
                    }
                },
            ]),
            app(ProviderCatalog::class),
        );

        $result = $manager->provisionServer('hetzner_cloud', [
            'name' => 'provider-foundation-test',
        ]);

        $this->assertSame('srv-123', $result->providerServerId);
        $this->assertSame('provider-foundation-test', $result->serverName);
    }

    public function test_provisioning_manager_rejects_unknown_provider_capability_requests(): void
    {
        $manager = new ProvisioningManager(
            new ProviderRegistry([]),
            app(ProviderCatalog::class),
        );

        $this->expectException(ProvisioningException::class);
        $this->expectExceptionMessage('No provider definition is registered for [unknown_provider].');

        $manager->capabilities('unknown_provider');
    }
}