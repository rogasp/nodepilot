<?php

namespace Tests\Feature;

use App\Domain\Provisioning\ProviderCatalog;
use App\Domain\Provisioning\ProviderDriver;
use App\Domain\Provisioning\ProviderRegistry;
use App\Domain\Provisioning\ProvisionedServerData;
use App\Domain\Provisioning\ProvisioningManager;
use App\Domain\Provisioning\Exceptions\ProvisioningException;
use App\Filament\Resources\Servers\ServerResource;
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

    public function test_provider_catalog_exposes_implemented_provider_keys_by_capability(): void
    {
        $catalog = app(ProviderCatalog::class);

        $this->assertSame(['hetzner_cloud', 'upcloud'], $catalog->implementedProviderKeys());
        $this->assertSame(['hetzner_cloud', 'upcloud'], $catalog->implementedProviderKeysSupporting('can_create'));
        $this->assertSame(['hetzner_cloud', 'upcloud'], $catalog->implementedProviderKeysSupporting('can_adopt'));
    }

    public function test_server_resource_maps_provider_urls_from_the_catalog_foundation(): void
    {
        $this->assertSame(ServerResource::getUrl('provision-hetzner'), ServerResource::provisionUrlForProvider('hetzner_cloud'));
        $this->assertSame(ServerResource::getUrl('adopt-hetzner'), ServerResource::adoptUrlForProvider('hetzner_cloud'));
        $this->assertSame(ServerResource::getUrl('provision-upcloud'), ServerResource::provisionUrlForProvider('upcloud'));
        $this->assertSame(ServerResource::getUrl('adopt-upcloud'), ServerResource::adoptUrlForProvider('upcloud'));
        $this->assertNull(ServerResource::adoptUrlForProvider('contabo'));
    }

    public function test_provider_catalog_exposes_provider_metadata_paths_and_location_labels(): void
    {
        $catalog = app(ProviderCatalog::class);

        $metadata = [
            'datacenter' => [
                'location' => [
                    'name' => 'fsn1',
                ],
            ],
            'server_type' => ['name' => 'cx22'],
        ];

        $this->assertSame('fsn1', $catalog->locationCode('hetzner_cloud', $metadata));
        $this->assertSame('Falkenstein, Germany', $catalog->locationLabel('hetzner_cloud', 'fsn1'));
        $this->assertSame('DE', $catalog->locationCountryIsoCode('hetzner_cloud', 'fsn1'));
        $this->assertSame('cx22', $catalog->metadataValue('hetzner_cloud', $metadata, 'instance_type'));
    }
}