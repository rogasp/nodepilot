<?php

namespace App\Domain\Provisioning;

use App\Domain\Provisioning\Exceptions\ProvisioningException;
use App\Models\Server;

class RefreshProviderMetadataService
{
    public function __construct(
        private readonly ProviderProjectManager $providerProjects,
        private readonly ProviderCatalog $providerCatalog,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function refresh(Server $server): array
    {
        $providerKey = trim((string) $server->provisioning_source);
        $providerServerId = trim((string) $server->provider_server_id);

        if ($providerKey === '' || $providerKey === 'manual' || $providerServerId === '') {
            throw new ProvisioningException('Only provider-backed servers with a provider server ID can refresh provider metadata.');
        }

        if (! $this->providerProjects->supports($providerKey)) {
            throw new ProvisioningException(sprintf('No provider project service is registered for [%s].', $providerKey));
        }

        $metadata = $this->providerCatalog->mergeMetadata(
            $providerKey,
            $server->provider_metadata_json,
            $this->providerProjects->fetchServerMetadata($providerKey, $providerServerId),
        );

        $server->forceFill([
            'provider_metadata_json' => $metadata,
            'provider_metadata_refreshed_at' => now(),
            'provisioning_state' => $server->provisioning_state === 'deleted' ? 'managed' : $server->provisioning_state,
            'is_active' => true,
        ])->save();

        return $metadata;
    }
}
