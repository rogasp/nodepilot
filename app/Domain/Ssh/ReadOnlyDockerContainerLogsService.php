<?php

namespace App\Domain\Ssh;

use App\Domain\Ssh\Exceptions\DockerContainerLogException;
use App\Models\ContainerSnapshot;
use App\Models\Server;
use App\Models\User;

class ReadOnlyDockerContainerLogsService
{
    public function __construct(private readonly SshExecutionService $executionService) {}

    public function view(Server $server, int $containerSnapshotId, ?User $user = null): string
    {
        if (! $server->has_docker) {
            throw new DockerContainerLogException('Docker container logs can only be viewed for Docker-enabled servers.');
        }

        $containerSnapshot = $server->containerSnapshots()->find($containerSnapshotId);

        if (! $containerSnapshot instanceof ContainerSnapshot) {
            throw new DockerContainerLogException('Only known container snapshots can be targeted.');
        }

        $result = $this->executionService->execute(
            $user,
            $server,
            new ReadOnlyDockerContainerLogsCommand($server, $containerSnapshot),
        );

        if (! $result->succeeded()) {
            $message = trim($result->errorOutput) !== ''
                ? trim($result->errorOutput)
                : sprintf('The Docker container log view failed with exit code %d.', $result->exitCode);

            throw new DockerContainerLogException($message);
        }

        return $result->output;
    }
}
