<?php

namespace App\Domain\Provisioning;

use App\Models\DiscoveredProviderServer;
use App\Models\Server;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

class DiscoveredProviderServerRegistry
{
    /**
     * @param  iterable<AdoptableServerData>  $servers
     */
    public function upsertPending(string $providerKey, iterable $servers, CarbonInterface $seenAt): void
    {
        foreach ($servers as $server) {
            if (! $server instanceof AdoptableServerData) {
                continue;
            }

            $record = DiscoveredProviderServer::query()->firstOrNew([
                'provider_key' => $providerKey,
                'provider_server_id' => $server->providerServerId,
            ]);

            $record->forceFill([
                'server_name' => $server->serverName,
                'preferred_host' => $server->preferredHost,
                'public_ipv4' => $server->publicIpv4,
                'public_ipv6' => $server->publicIpv6,
                'region' => $server->region,
                'image' => $server->image,
                'instance_type' => $server->instanceType,
                'provider_status' => $server->status,
                'provider_metadata_json' => $server->providerMetadata,
                'first_discovered_at' => $record->exists ? $record->first_discovered_at : $seenAt,
                'last_seen_at' => $seenAt,
                'resolved_at' => null,
                'resolution' => null,
                'adopted_server_id' => null,
            ])->save();
        }
    }

    /**
     * @param  list<string>  $providerServerIds
     */
    public function resolveMissingPending(string $providerKey, array $providerServerIds, CarbonInterface $seenAt): void
    {
        $query = DiscoveredProviderServer::query()
            ->pending()
            ->where('provider_key', $providerKey);

        if ($providerServerIds !== []) {
            $query->whereNotIn('provider_server_id', $providerServerIds);
        }

        $query->update([
            'resolved_at' => $seenAt,
            'resolution' => 'provider_missing',
        ]);
    }

    public function resolveAsAdopted(DiscoveredProviderServer $discoveredServer, Server $server, CarbonInterface $resolvedAt): void
    {
        $discoveredServer->forceFill([
            'resolved_at' => $resolvedAt,
            'resolution' => 'adopted',
            'adopted_server_id' => $server->getKey(),
        ])->save();
    }

    /**
     * @return Collection<int, DiscoveredProviderServer>
     */
    public function pending(): Collection
    {
        return DiscoveredProviderServer::query()
            ->pending()
            ->orderBy('provider_key')
            ->orderByDesc('last_seen_at')
            ->orderBy('server_name')
            ->get();
    }

    public function pendingCount(): int
    {
        return DiscoveredProviderServer::query()->pending()->count();
    }
}
