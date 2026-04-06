<?php

namespace App\Domain\Telemetry;

use App\Domain\Ssh\Exceptions\ServerStatusCollectionException;
use App\Domain\Ssh\RefreshServerStatusService;
use App\Domain\Ssh\RuntimeTelemetryData;
use App\Domain\Ssh\RuntimeTelemetrySnapshotStore;
use App\Models\Server;
use App\Models\ServerStatus;

class IngestRuntimeTelemetryService
{
    public function __construct(
        private readonly RuntimeTelemetrySnapshotStore $snapshotStore,
        private readonly RefreshServerStatusService $refreshServerStatus,
    ) {}

    public function ingest(Server $server, RuntimeTelemetryData $telemetry): ServerStatus
    {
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

        return $snapshot;
    }
}