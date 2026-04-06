<?php

namespace App\Domain\Ssh;

use App\Models\Server;

final readonly class ReadOnlyServerStatusCommand implements SshCommand
{
    public function __construct(private Server $server) {}

    public function transportCapability(): string
    {
        return 'server_status';
    }

    public function actionType(): string
    {
        return 'server.refresh_status';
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
            'sh',
            '-lc',
            <<<'SCRIPT'
set -eu
printf '%s\n' '__NODEPILOT_SECTION__:os_release'
cat /etc/os-release
printf '%s\n' '__NODEPILOT_SECTION__:kernel'
uname -r
printf '%s\n' '__NODEPILOT_SECTION__:uptime'
cat /proc/uptime
printf '%s\n' '__NODEPILOT_SECTION__:loadavg'
cat /proc/loadavg
printf '%s\n' '__NODEPILOT_SECTION__:memory'
free -m
printf '%s\n' '__NODEPILOT_SECTION__:disk'
df -kP /
printf '%s\n' '__NODEPILOT_SECTION__:docker_version'
if command -v docker >/dev/null 2>&1; then
    docker version --format '{{.Server.Version}}' 2>/dev/null || docker --version 2>/dev/null || true
fi
printf '%s\n' '__NODEPILOT_SECTION__:docker_compose_version'
if command -v docker >/dev/null 2>&1; then
    docker compose version --short 2>/dev/null || docker compose version 2>/dev/null || true
fi
SCRIPT,
        ];
    }

    public function parameters(): array
    {
        return [
            'profile' => 'read_only_status',
            'commands' => [
                'cat /etc/os-release',
                'uname -r',
                'cat /proc/uptime',
                'cat /proc/loadavg',
                'free -m',
                'df -kP /',
                'docker version --format {{.Server.Version}} || docker --version',
                'docker compose version --short || docker compose version',
            ],
        ];
    }

    public function timeoutSeconds(): int
    {
        return 20;
    }
}
