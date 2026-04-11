<?php

namespace App\Domain\Provisioning;

use App\Domain\Actions\AuditLogService;
use App\Jobs\InstallRuntimeTelemetryAgentJob;
use App\Models\DiscoveredProviderServer;
use App\Models\Server;
use App\Models\SshKey;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdoptDiscoveredProviderServerService
{
    public function __construct(
        private readonly AuditLogService $auditLog,
        private readonly DiscoveredProviderServerRegistry $registry,
        private readonly HetznerCloudProjectService $hetznerProjects,
        private readonly HetznerServerLabelBuilder $hetznerLabels,
        private readonly UpCloudProjectService $upcloudProjects,
        private readonly UpCloudLabelBuilder $upcloudLabels,
    ) {}

    public function adopt(DiscoveredProviderServer $discoveredServer, string $runtimeTelemetryTransport, ?User $user = null): Server
    {
        if ($discoveredServer->resolved_at !== null) {
            throw new Exceptions\ProvisioningException('That discovered server has already been resolved.');
        }

        if (! in_array($runtimeTelemetryTransport, ['ssh', 'push'], true)) {
            throw new Exceptions\ProvisioningException('The requested runtime telemetry transport is not supported.');
        }

        $existingServer = Server::query()
            ->where('provisioning_source', $discoveredServer->provider_key)
            ->where('provider_server_id', $discoveredServer->provider_server_id)
            ->first();

        if ($existingServer instanceof Server) {
            $this->registry->resolveAsAdopted($discoveredServer, $existingServer, now());

            return $existingServer;
        }

        $preferredHost = $this->preferredHost($discoveredServer);

        if ($preferredHost === null) {
            throw new Exceptions\ProvisioningException('The discovered provider server does not currently expose a public IP address for SSH bootstrap.');
        }

        $sshKey = SshKey::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->first();

        if (! $sshKey instanceof SshKey) {
            throw new Exceptions\ProvisioningException('At least one active SSH key is required before discovered servers can be added to Nodepilot.');
        }

        $slug = $this->uniqueSlug($discoveredServer->server_name);
        $environment = 'prod';
        $providerMetadata = $this->syncProviderLabels(
            providerKey: $discoveredServer->provider_key,
            providerServerId: $discoveredServer->provider_server_id,
            providerMetadata: is_array($discoveredServer->provider_metadata_json) ? $discoveredServer->provider_metadata_json : [],
            slug: $slug,
            environment: $environment,
        );

        $server = DB::transaction(function () use ($discoveredServer, $runtimeTelemetryTransport, $user, $sshKey, $slug, $environment, $preferredHost, $providerMetadata): Server {
            $server = Server::create([
                'name' => $discoveredServer->server_name,
                'slug' => $slug,
                'description' => $this->description($discoveredServer),
                'provisioning_source' => $discoveredServer->provider_key,
                'provider_server_id' => $discoveredServer->provider_server_id,
                'provisioning_state' => 'awaiting_ssh',
                'provider_metadata_json' => $providerMetadata,
                'provider_metadata_refreshed_at' => $discoveredServer->last_seen_at ?? now(),
                'host' => $preferredHost,
                'port' => 22,
                'connection_type' => 'ssh',
                'ssh_user' => 'root',
                'auth_method' => 'ssh_key',
                'runtime_telemetry_transport' => $runtimeTelemetryTransport,
                'runtime_telemetry_token' => $runtimeTelemetryTransport === 'push' ? Str::random(64) : null,
                'ssh_key_id' => $sshKey->getKey(),
                'environment' => $environment,
                'has_docker' => false,
                'is_active' => true,
                'provisioned_at' => $this->providerProvisionedAt($providerMetadata) ?? now(),
                'tags' => null,
            ]);

            $action = $this->auditLog->start(
                user: $user,
                server: $server,
                actionType: 'server.adopt',
                targetType: 'server',
                targetName: $server->name,
                parameters: [
                    'provider_key' => $discoveredServer->provider_key,
                    'provider_server_id' => $discoveredServer->provider_server_id,
                    'source' => 'discovered_provider_server',
                    'runtime_telemetry_transport' => $runtimeTelemetryTransport,
                ],
            );

            $this->auditLog->markSucceeded(
                $action,
                sprintf(
                    'Added discovered %s server %s to Nodepilot using %s runtime telemetry.',
                    $discoveredServer->provider_key,
                    $discoveredServer->server_name,
                    $runtimeTelemetryTransport === 'push' ? 'push-agent' : 'SSH-only',
                ),
            );

            $this->registry->resolveAsAdopted($discoveredServer, $server, now());

            return $server;
        });

        $this->dispatchAutomaticPushAgentInstall($server, $user);

        return $server;
    }

    private function dispatchAutomaticPushAgentInstall(Server $server, ?User $user): void
    {
        if ($server->runtime_telemetry_transport !== 'push' || blank($server->runtime_telemetry_token) || $server->ssh_user !== 'root') {
            return;
        }

        $bootstrapAction = $this->auditLog->start(
            user: $user,
            server: $server,
            actionType: 'server.install_runtime_telemetry_agent',
            targetType: 'server',
            targetName: $server->name,
            parameters: [
                'automatic' => true,
                'queued_from' => 'discovered_provider_server',
                'perform_package_upgrade' => true,
            ],
        );

        $this->auditLog->appendOutput($bootstrapAction, sprintf("[%s] Bootstrap queued. Waiting for SSH to become reachable.\n", now()->format('Y-m-d H:i:s')));
        $this->auditLog->markPending($bootstrapAction);

        InstallRuntimeTelemetryAgentJob::dispatch(
            $server,
            $user,
            true,
            $bootstrapAction->id,
        );
    }

    /**
     * @param  array<string, mixed>  $providerMetadata
     * @return array<string, mixed>
     */
    private function syncProviderLabels(string $providerKey, string $providerServerId, array $providerMetadata, string $slug, string $environment): array
    {
        return match ($providerKey) {
            'hetzner_cloud' => $this->hetznerProjects->syncServerLabels(
                $providerServerId,
                array_merge(
                    collect(data_get($providerMetadata, 'labels', []))
                        ->filter(fn (mixed $value, mixed $key): bool => is_string($key) && is_string($value) && trim((string) $key) !== '' && trim((string) $value) !== '')
                        ->mapWithKeys(fn (string $value, string $key): array => [$key => $value])
                        ->all(),
                    $this->hetznerLabels->nodepilotLabels(slug: $slug, environment: $environment),
                ),
            ),
            'upcloud' => $this->upcloudProjects->syncServerLabels(
                $providerServerId,
                array_merge(
                    collect(data_get($providerMetadata, 'nodepilot.labels', []))
                        ->filter(fn (mixed $value, mixed $key): bool => is_string($key) && is_string($value) && trim((string) $key) !== '' && trim((string) $value) !== '')
                        ->mapWithKeys(fn (string $value, string $key): array => [$key => $value])
                        ->all(),
                    collect($this->upcloudLabels->nodepilotLabels(slug: $slug, environment: $environment))
                        ->mapWithKeys(fn (array $label): array => [($label['key'] ?? '') => ($label['value'] ?? '')])
                        ->filter(fn (mixed $value, mixed $key): bool => is_string($key) && $key !== '' && is_string($value) && $value !== '')
                        ->all(),
                ),
            ),
            default => $providerMetadata,
        };
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name);
        $base = $base !== '' ? $base : 'discovered-server';
        $slug = $base;
        $suffix = 2;

        while (Server::query()->where('slug', $slug)->exists()) {
            $slug = sprintf('%s-%d', $base, $suffix);
            $suffix++;
        }

        return $slug;
    }

    private function preferredHost(DiscoveredProviderServer $discoveredServer): ?string
    {
        foreach ([$discoveredServer->preferred_host, $discoveredServer->public_ipv4, $discoveredServer->public_ipv6] as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }

    private function description(DiscoveredProviderServer $discoveredServer): ?string
    {
        $parts = array_filter([
            $discoveredServer->instance_type ? sprintf('Type: %s', $discoveredServer->instance_type) : null,
            $discoveredServer->image ? sprintf('Image: %s', $discoveredServer->image) : null,
            $discoveredServer->region ? sprintf('Location: %s', strtoupper($discoveredServer->region)) : null,
        ]);

        return $parts === [] ? null : implode("\n", $parts);
    }

    /**
     * @param  array<string, mixed>  $providerMetadata
     */
    private function providerProvisionedAt(array $providerMetadata): ?Carbon
    {
        foreach ([data_get($providerMetadata, 'created'), data_get($providerMetadata, 'created_at')] as $candidate) {
            if (! is_string($candidate) || trim($candidate) === '') {
                continue;
            }

            try {
                return Carbon::parse($candidate);
            } catch (\Throwable) {
                continue;
            }
        }

        return null;
    }
}
