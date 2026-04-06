<?php

namespace App\Domain\Ssh;

use App\Domain\Ssh\Exceptions\ServerStatusCollectionException;
use App\Models\Server;
use App\Models\ServerStatus;
use App\Models\User;

class RefreshServerStatusService
{
    public function __construct(
        private readonly ReadOnlyServerStatusCollector $collector,
        private readonly ServerStatusSnapshotStore $snapshotStore,
    ) {}

    public function refresh(Server $server, ?User $user = null): ServerStatus
    {
        try {
            $statusData = $this->collector->collect($server, $user);
        } catch (ServerStatusCollectionException $exception) {
            $server->forceFill([
                'last_status' => 'connection_failed',
            ])->save();

            throw $exception;
        }

        $snapshot = $this->snapshotStore->store($server, $statusData);

        $hasDocker = $snapshot->docker_version !== null;

        $server->forceFill([
            'last_status' => 'online',
            'last_seen_at' => $snapshot->collected_at,
            'has_docker' => $hasDocker,
        ])->save();

        return $snapshot;
    }
}
