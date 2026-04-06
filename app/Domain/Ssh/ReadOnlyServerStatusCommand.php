<?php

namespace App\Domain\Ssh;

use App\Models\Server;

final readonly class ReadOnlyServerStatusCommand implements SshCommand
{
    public function __construct(private Server $server) {}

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
            ],
        ];
    }

    public function timeoutSeconds(): int
    {
        return 20;
    }
}