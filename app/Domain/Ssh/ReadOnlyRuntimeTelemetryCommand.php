<?php

namespace App\Domain\Ssh;

use App\Models\Server;

final readonly class ReadOnlyRuntimeTelemetryCommand implements SshCommand
{
    public function __construct(private Server $server) {}

    public function transportCapability(): string
    {
        return 'runtime_telemetry';
    }

    public function actionType(): string
    {
        return 'server.refresh_runtime_telemetry';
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
            'profile' => 'runtime_telemetry',
            'commands' => [
                'cat /proc/uptime',
                'cat /proc/loadavg',
                'free -m',
                'df -kP /',
            ],
        ];
    }

    public function timeoutSeconds(): int
    {
        return 10;
    }
}
