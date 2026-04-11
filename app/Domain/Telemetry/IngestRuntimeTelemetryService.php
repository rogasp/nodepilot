<?php

namespace App\Domain\Telemetry;

use App\Domain\Actions\AuditLogService;
use App\Domain\Ssh\Exceptions\ServerStatusCollectionException;
use App\Domain\Ssh\RefreshServerStatusService;
use App\Domain\Ssh\RuntimeTelemetryData;
use App\Domain\Ssh\RuntimeTelemetrySnapshotStore;
use App\Models\Server;
use App\Models\ServerStatus;
use Throwable;

class IngestRuntimeTelemetryService
{
    public function __construct(
        private readonly RuntimeTelemetrySnapshotStore $snapshotStore,
        private readonly RefreshServerStatusService $refreshServerStatus,
        private readonly AuditLogService $auditLog,
        private readonly PushTelemetrySettingsManager $settings,
    ) {}

    /**
     * @param  array<string, mixed>  $diagnostics
     */
    public function ingest(Server $server, RuntimeTelemetryData $telemetry, array $diagnostics = []): ServerStatus
    {
        $serverAction = $this->auditLog->start(
            user: null,
            server: $server,
            actionType: 'runtime_telemetry.push_ingest',
            targetType: 'runtime_telemetry',
            targetName: 'Push Agent',
            parameters: [
                'transport' => 'push',
                'filesystem' => $telemetry->filesystem,
                'mount_point' => $telemetry->mountPoint,
                'agent_version' => $diagnostics['agent_version'] ?? null,
                'settings_revision' => $diagnostics['settings_revision'] ?? null,
            ],
        );

        try {
            $baseline = $server->statuses()
                ->latest('collected_at')
                ->first();

            if (! $baseline instanceof ServerStatus) {
                try {
                    $baseline = $this->refreshServerStatus->refresh($server);
                } catch (ServerStatusCollectionException $exception) {
                    throw new RuntimeTelemetryIngestException(
                        sprintf('A baseline status snapshot is required before push telemetry can be merged: %s', $exception->getMessage()),
                        previous: $exception,
                    );
                }
            }

            $snapshot = $this->snapshotStore->store($server, $baseline, $telemetry);

            $server->forceFill([
                'last_status' => 'online',
                'last_seen_at' => $snapshot->collected_at,
            ])->save();

            $server = $this->settings->recordDiagnostics($server->fresh(), $diagnostics);
        } catch (Throwable $throwable) {
            $this->auditLog->markFailed($serverAction, $throwable->getMessage());

            throw $throwable;
        }

        $this->auditLog->markSucceeded($serverAction, json_encode([
            'status' => 'accepted',
            'transport' => 'push',
            'observed_at' => $snapshot->collected_at?->toIso8601String(),
            'agent_version' => $server->push_agent_version,
            'settings_revision' => $server->push_agent_last_reported_settings_revision,
            'collection_duration_ms' => $server->push_agent_last_collection_duration_ms,
            'collection_complete' => $server->push_agent_last_collection_complete,
            'cpu_load_1' => $snapshot->cpu_load_1,
            'memory_used_mb' => $snapshot->memory_used_mb,
            'disk_used_kb' => $snapshot->disk_used_kb,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: null);

        return $snapshot;
    }
}
