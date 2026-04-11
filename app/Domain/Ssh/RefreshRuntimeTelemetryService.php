<?php

namespace App\Domain\Ssh;

use App\Domain\Ssh\Exceptions\ServerStatusCollectionException;
use App\Models\Server;
use App\Models\ServerStatus;
use App\Models\User;

class RefreshRuntimeTelemetryService
{
    public function __construct(
        private readonly ReadOnlyRuntimeTelemetryCollector $collector,
        private readonly RuntimeTelemetrySnapshotStore $snapshotStore,
        private readonly RefreshServerStatusService $refreshServerStatus,
    ) {}

    public function refresh(Server $server, ?User $user = null): ServerStatus
    {
        $baseline = $server->latestStatusSnapshot()->first();

        if (! $baseline instanceof ServerStatus) {
            return $this->refreshServerStatus->refresh($server, $user);
        }

        try {
            $telemetry = $this->collector->collect($server, $user);
        } catch (ServerStatusCollectionException $exception) {
            $server->forceFill([
                'last_status' => 'connection_failed',
            ])->save();

            throw $exception;
        }

        $snapshot = $this->snapshotStore->store($server, $baseline, $telemetry);

        $server->forceFill([
            'last_status' => 'online',
            'last_seen_at' => $snapshot->collected_at,
        ])->save();

        return $snapshot;
    }
}
