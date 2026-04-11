<?php

namespace App\Domain\Provisioning;

use App\Domain\Provisioning\Exceptions\ProvisioningException;

class ProvisioningManager
{
    public function __construct(
        private ProviderRegistry $registry,
        private ProviderCatalog $providers,
    ) {}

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
        $capabilities = $this->providers->capabilities($providerKey);

        if ($capabilities === []) {
            throw new ProvisioningException(sprintf('No provider definition is registered for [%s].', $providerKey));
        }

        return $capabilities;
    }
}
