<?php

namespace App\Domain\Ssh;

use App\Domain\Ssh\Exceptions\DockerContainerSnapshotCollectionException;
use App\Domain\Ssh\Exceptions\ServerStatusCollectionException;
use App\Models\Server;
use App\Models\ServerStatus;
use App\Models\User;

class RefreshServerStatusService
{
    public function __construct(
        private readonly ReadOnlyServerStatusCollector $collector,
        private readonly ServerStatusSnapshotStore $snapshotStore,
        private readonly RefreshDockerContainerSnapshotsService $refreshDockerContainerSnapshots,
        private readonly DockerContainerSnapshotStore $dockerContainerSnapshotStore,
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
        $shouldMarkManaged = in_array($server->provisioning_state, ['awaiting_ssh', 'bootstrap_pending'], true);
        $managedAt = $server->managed_at;

        if (($shouldMarkManaged || $server->provisioning_state === 'managed') && $managedAt === null) {
            $managedAt = $snapshot->collected_at;
        }

        $server->forceFill([
            'last_status' => 'online',
            'last_seen_at' => $snapshot->collected_at,
            'has_docker' => $hasDocker,
            'provisioning_state' => $shouldMarkManaged ? 'managed' : $server->provisioning_state,
            'managed_at' => $managedAt,
        ])->save();

        if ($hasDocker) {
            try {
                $this->refreshDockerContainerSnapshots->refresh($server, $user);
            } catch (DockerContainerSnapshotCollectionException $exception) {
                if (! TransientSshFailureDetector::isTransient($exception)) {
                    throw $exception;
                }
            }
        } else {
            $this->dockerContainerSnapshotStore->replace($server, []);
        }

        return $snapshot;
    }
}
