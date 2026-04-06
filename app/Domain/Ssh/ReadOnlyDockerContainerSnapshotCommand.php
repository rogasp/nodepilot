<?php

namespace App\Domain\Ssh;

use App\Models\Server;

final readonly class ReadOnlyDockerContainerSnapshotCommand implements SshCommand
{
    public function __construct(private Server $server) {}

    public function transportCapability(): string
    {
        return 'docker_container_inventory';
    }

    public function actionType(): string
    {
        return 'docker.refresh_container_snapshots';
    }

    public function targetType(): string
    {
        return 'server';
    }

    public function targetName(): string
    {
        return $this->server->slug;
    }

    public function command(): array
    {
        return [
            'docker',
            'ps',
            '-a',
            '--no-trunc',
            '--format',
            '{{json .}}',
        ];
    }

    public function parameters(): array
    {
        return [
            'profile' => 'docker_container_inventory',
            'commands' => [
                'docker ps -a --no-trunc --format {{json .}}',
            ],
        ];
    }

    public function timeoutSeconds(): int
    {
        return 20;
    }
}
