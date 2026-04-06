<?php

namespace App\Domain\Ssh;

use App\Domain\Ssh\Exceptions\DockerContainerSnapshotCollectionException;
use App\Models\Server;
use App\Models\User;

class ReadOnlyDockerContainerSnapshotCollector
{
    public function __construct(
        private readonly SshExecutionService $executionService,
        private readonly ReadOnlyDockerContainerSnapshotParser $parser,
    ) {}

    /**
     * @return list<DockerContainerSnapshotData>
     */
    public function collect(Server $server, ?User $user = null): array
    {
        if (! $server->has_docker) {
            throw new DockerContainerSnapshotCollectionException('Docker container inventory can only be collected for Docker-enabled servers.');
        }

        $result = $this->executionService->execute($user, $server, new ReadOnlyDockerContainerSnapshotCommand($server));

        if (! $result->succeeded()) {
            $message = trim($result->errorOutput) !== ''
                ? trim($result->errorOutput)
                : sprintf('The Docker container inventory probe failed with exit code %d.', $result->exitCode);

            throw new DockerContainerSnapshotCollectionException($message);
        }

        return $this->parser->parse($result->output);
    }
}
