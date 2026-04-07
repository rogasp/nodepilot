<?php

namespace App\Domain\Provisioning;

class ProvisioningManager
{
    public function __construct(private ProviderRegistry $registry) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function provisionServer(string $providerKey, array $input): ProvisionedServerData
    {
        return $this->registry->driver($providerKey)->createServer($input);
    }

    /**
     * @return list<string>
     */
    public function capabilities(string $providerKey): array
    {
        return $this->registry->driver($providerKey)->capabilities();
    }
}