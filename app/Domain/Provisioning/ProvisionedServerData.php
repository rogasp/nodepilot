<?php

namespace App\Domain\Provisioning;

readonly class ProvisionedServerData
{
    /**
     * @param  list<string>  $privateNetworks
     * @param  array<string, mixed>  $providerMetadata
     */
    public function __construct(
        public string $providerKey,
        public string $providerServerId,
        public string $serverName,
        public ?string $preferredHost,
        public ?string $publicIpv4,
        public ?string $publicIpv6,
        public array $privateNetworks,
        public ?string $defaultSshUser,
        public ?string $region,
        public ?string $image,
        public ?string $instanceType,
        public string $provisioningState,
        public array $providerMetadata,
    ) {}
}
