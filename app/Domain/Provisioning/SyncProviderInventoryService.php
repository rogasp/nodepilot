<?php

namespace App\Domain\Provisioning;

use App\Domain\Provisioning\Exceptions\ProvisioningException;
use App\Models\Server;
use Carbon\CarbonInterface;

class SyncProviderInventoryService
{
    public function __construct(private readonly ProviderProjectManager $providerProjects) {}

    /**
     * @return array{provider:string,updated:int,deleted:int,restored:int}
     */
    public function syncProvider(string $providerKey): array
    {
        if (! $this->providerProjects->supports($providerKey)) {
            throw new ProvisioningException(sprintf('No provider project service is registered for [%s].', $providerKey));
        }

        $syncedAt = now();
        $remoteServers = collect($this->providerProjects->listServers($providerKey))
            ->keyBy(fn (AdoptableServerData $server): string => $server->providerServerId);

        $updated = 0;
        $deleted = 0;
        $restored = 0;

        $localServers = Server::query()
            ->where('provisioning_source', $providerKey)
            ->whereNotNull('provider_server_id')
            ->orderBy('id')
            ->get();

        foreach ($localServers as $server) {
            $providerServerId = trim((string) $server->provider_server_id);

            if ($providerServerId === '') {
                continue;
            }

            $remote = $remoteServers->pull($providerServerId);

            if ($remote instanceof AdoptableServerData) {
                $updated++;

                if ($this->syncExistingServer($server, $remote, $syncedAt)) {
                    $restored++;
                }

                continue;
            }

            if ($this->markServerDeleted($server, $syncedAt)) {
                $deleted++;
            }
        }

        return [
            'provider' => $providerKey,
            'updated' => $updated,
            'deleted' => $deleted,
            'restored' => $restored,
        ];
    }

    private function syncExistingServer(Server $server, AdoptableServerData $remote, CarbonInterface $syncedAt): bool
    {
        $wasDeleted = $server->provisioning_state === 'deleted';
        $metadata = $remote->providerMetadata;

        if (! is_array($metadata)) {
            $metadata = [];
        }

        if (is_array(data_get($metadata, 'nodepilot'))) {
            data_forget($metadata, 'nodepilot.inventory_missing');
            data_forget($metadata, 'nodepilot.inventory_missing_at');
        }

        $server->forceFill([
            'provider_metadata_json' => $metadata,
            'provider_metadata_refreshed_at' => $syncedAt,
            'provisioning_state' => $wasDeleted
                ? 'managed'
                : ($server->provisioning_state ?: 'managed'),
            'is_active' => true,
            'last_status' => $wasDeleted && $server->last_status === 'provider_deleted'
                ? null
                : $server->last_status,
        ])->save();

        return $wasDeleted;
    }

    private function markServerDeleted(Server $server, CarbonInterface $syncedAt): bool
    {
        $alreadyDeleted = $server->provisioning_state === 'deleted' && $server->is_active === false;
        $metadata = is_array($server->provider_metadata_json) ? $server->provider_metadata_json : [];

        data_set($metadata, 'nodepilot.inventory_missing', true);
        data_set($metadata, 'nodepilot.inventory_missing_at', $syncedAt->toIso8601String());

        $server->forceFill([
            'provider_metadata_json' => $metadata,
            'provider_metadata_refreshed_at' => $syncedAt,
            'provisioning_state' => 'deleted',
            'is_active' => false,
            'last_status' => 'provider_deleted',
        ])->save();

        return ! $alreadyDeleted;
    }
}