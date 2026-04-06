<?php

namespace App\Domain\Ssh;

use App\Domain\Ssh\Exceptions\DockerContainerActionException;
use App\Models\ContainerSnapshot;
use App\Models\Server;
use App\Models\User;

class ExecuteDockerContainerActionService
{
    public function __construct(private readonly SshExecutionService $executionService) {}

    public function execute(Server $server, int $containerSnapshotId, string $operation, ?User $user = null): SshExecutionResult
    {
        if (! $server->has_docker) {
            throw new DockerContainerActionException('Docker container actions can only be run for Docker-enabled servers.');
        }

        $containerSnapshot = $server->containerSnapshots()->find($containerSnapshotId);

        if (! $containerSnapshot instanceof ContainerSnapshot) {
            throw new DockerContainerActionException('Only known container snapshots can be targeted.');
        }

        $result = $this->executionService->execute(
            $user,
            $server,
            new DockerContainerActionCommand($server, $containerSnapshot, $operation),
        );

        if (! $result->succeeded()) {
            $message = trim($result->errorOutput) !== ''
                ? trim($result->errorOutput)
                : sprintf('The Docker container %s action failed with exit code %d.', $operation, $result->exitCode);

            throw new DockerContainerActionException($message);
        }

        return $result;
    }
}
