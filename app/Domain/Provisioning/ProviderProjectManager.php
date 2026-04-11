<?php

namespace App\Domain\Provisioning;

use App\Domain\Provisioning\Exceptions\ProvisioningException;

class ProviderProjectManager
{
    /**
     * @param  iterable<ProviderProjectService>  $services
     */
    public function __construct(iterable $services)
    {
        foreach ($services as $service) {
            $this->services[$service->key()] = $service;
        }
    }

    /**
     * @var array<string, ProviderProjectService>
     */
    private array $services = [];

    public function supports(?string $providerKey): bool
    {
        return is_string($providerKey) && $providerKey !== '' && array_key_exists($providerKey, $this->services);
    }

    public function deleteServer(string $providerKey, string $serverId): void
    {
        $this->service($providerKey)->deleteServer($serverId);
    }

    public function startServer(string $providerKey, string $serverId): void
    {
        $this->service($providerKey)->startServer($serverId);
    }

    public function stopServer(string $providerKey, string $serverId): void
    {
        $this->service($providerKey)->stopServer($serverId);
    }

    public function restartServer(string $providerKey, string $serverId): void
    {
        $this->service($providerKey)->restartServer($serverId);
    }

    /**
     * @return list<AdoptableServerData>
     */
    public function listServers(string $providerKey): array
    {
        return $this->service($providerKey)->listServers();
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchServerMetadata(string $providerKey, string $serverId): array
    {
        return $this->service($providerKey)->fetchServerMetadata($serverId);
    }

    /**
     * @return array<string, mixed>
     */
    public function clearNodepilotLabels(string $providerKey, string $serverId): array
    {
        return $this->service($providerKey)->clearNodepilotLabels($serverId);
    }

    private function service(string $providerKey): ProviderProjectService
    {
        $service = $this->services[$providerKey] ?? null;

        if ($service instanceof ProviderProjectService) {
            return $service;
        }

        throw new ProvisioningException(sprintf('No provider project service is registered for [%s].', $providerKey));
    }
}
