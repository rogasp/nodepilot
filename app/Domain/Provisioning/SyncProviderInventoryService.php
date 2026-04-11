<?php

namespace App\Domain\Provisioning;

use App\Domain\Provisioning\Exceptions\ProvisioningException;
use App\Domain\Ssh\ManagedKnownHostsService;
use App\Models\Server;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

class SyncProviderInventoryService
{
    public function __construct(
        private readonly ProviderProjectManager $providerProjects,
        private readonly ProviderCatalog $providerCatalog,
        private readonly DiscoveredProviderServerRegistry $discoveredServers,
        private readonly ManagedKnownHostsService $knownHosts,
    ) {}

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

        $remainingRemoteServers = $remoteServers->values();

        $this->discoveredServers->upsertPending($providerKey, $remainingRemoteServers, $syncedAt);
        $this->discoveredServers->resolveMissingPending(
            $providerKey,
            $remainingRemoteServers
                ->map(fn (AdoptableServerData $server): string => $server->providerServerId)
                ->all(),
            $syncedAt,
        );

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
        $metadata = $this->providerCatalog->mergeMetadata(
            $server->provisioning_source,
            $server->provider_metadata_json,
            is_array($remote->providerMetadata) ? $remote->providerMetadata : [],
        );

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

        $this->cleanupManagedKnownHosts($server);

        $server->containerSnapshots()->delete();
        $server->dockerProjects()->delete();
        $server->statuses()->delete();

        $server->forceFill([
            'provider_metadata_json' => null,
            'provider_metadata_refreshed_at' => null,
            'provisioning_state' => 'deleted',
            'is_active' => false,
            'provisioned_at' => null,
            'managed_at' => null,
            'runtime_telemetry_transport' => 'ssh',
            'runtime_telemetry_token' => null,
            'has_docker' => false,
            'last_seen_at' => null,
            'last_status' => null,
        ])->save();

        return ! $alreadyDeleted;
    }

    private function cleanupManagedKnownHosts(Server $server): void
    {
        try {
            $this->knownHosts->removeHost($server->host);
        } catch (\RuntimeException $exception) {
            Log::warning('Managed SSH known_hosts cleanup failed during provider inventory delete mark.', [
                'server_id' => $server->getKey(),
                'server_host' => $server->host,
                'exception_message' => $exception->getMessage(),
            ]);
        }
    }
}
