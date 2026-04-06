<?php

namespace App\Domain\Ssh;

use App\Domain\Ssh\Exceptions\DockerContainerActionException;
use App\Models\ContainerSnapshot;
use App\Models\Server;

final readonly class DockerContainerActionCommand implements SshCommand
{
    public const ACTION_START = 'start';

    public const ACTION_STOP = 'stop';

    public const ACTION_RESTART = 'restart';

    public function __construct(
        private Server $server,
        private ContainerSnapshot $containerSnapshot,
        private string $operation,
    ) {
        if (! in_array($this->operation, self::allowedOperations(), true)) {
            throw new DockerContainerActionException(sprintf('Unsupported Docker container action [%s].', $this->operation));
        }
    }

    public function transportCapability(): string
    {
        return 'docker_container_action';
    }

    /**
     * @return list<string>
     */
    public static function allowedOperations(): array
    {
        return [
            self::ACTION_START,
            self::ACTION_STOP,
            self::ACTION_RESTART,
        ];
    }

    public function actionType(): string
    {
        return 'docker.container.'.$this->operation;
    }

    public function targetType(): string
    {
        return 'container';
    }

    public function targetName(): string
    {
        return $this->containerSnapshot->container_name;
    }

    public function command(): array
    {
        return [
            'docker',
            'container',
            $this->operation,
            $this->containerSnapshot->container_name,
        ];
    }

    public function parameters(): array
    {
        return [
            'operation' => $this->operation,
            'container_snapshot_id' => $this->containerSnapshot->id,
            'container_name' => $this->containerSnapshot->container_name,
            'image' => $this->containerSnapshot->image,
        ];
    }

    public function timeoutSeconds(): int
    {
        return 30;
    }
}
