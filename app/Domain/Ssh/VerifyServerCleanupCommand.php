<?php

namespace App\Domain\Ssh;

use App\Models\Server;

final readonly class VerifyServerCleanupCommand implements SshCommand
{
    public function __construct(private Server $server) {}

    public function transportCapability(): string
    {
        return 'server_bootstrap';
    }

    public function actionType(): string
    {
        return 'server.verify_cleanup';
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
            $this->script(),
        ];
    }

    public function parameters(): array
    {
        return [
            'profile' => 'verify_cleanup',
            'commands' => [
                'verify absence of Nodepilot cleanup artifacts',
                'verify systemd service is inactive and not enabled',
                'verify nodepilot-agent user and group are absent',
            ],
        ];
    }

    public function timeoutSeconds(): int
    {
        return 30;
    }

    private function script(): string
    {
        return <<<'SCRIPT'
set -eu

failures=0

section() {
    printf '%s\n' "__NODEPILOT_SECTION__:$1"
}

mark_ok() {
    printf 'OK: %s\n' "$1"
}

mark_found() {
    printf 'FOUND: %s\n' "$1"
    failures=$((failures + 1))
}

check_absent_path() {
    if [ -e "$1" ]; then
        mark_found "$1"
    else
        mark_ok "$1"
    fi
}

section service
if command -v systemctl >/dev/null 2>&1; then
    if systemctl is-active --quiet nodepilot-runtime-telemetry-agent.service; then
        mark_found 'systemd active: nodepilot-runtime-telemetry-agent.service'
    else
        mark_ok 'systemd active: nodepilot-runtime-telemetry-agent.service'
    fi

    if systemctl is-enabled --quiet nodepilot-runtime-telemetry-agent.service; then
        mark_found 'systemd enabled: nodepilot-runtime-telemetry-agent.service'
    else
        mark_ok 'systemd enabled: nodepilot-runtime-telemetry-agent.service'
    fi
else
    printf 'SKIP: systemctl not available\n'
fi

section filesystem
check_absent_path /etc/systemd/system/nodepilot-runtime-telemetry-agent.service
check_absent_path /etc/nodepilot/runtime-telemetry-agent.env
check_absent_path /etc/nodepilot
check_absent_path /opt/nodepilot/bin/nodepilot-runtime-telemetry-agent.py
check_absent_path /opt/nodepilot/bin
check_absent_path /opt/nodepilot
check_absent_path /opt/nodemailer
check_absent_path /tmp/nodepilot-runtime-telemetry-agent

section identity
if id nodepilot-agent >/dev/null 2>&1; then
    mark_found 'user: nodepilot-agent'
else
    mark_ok 'user: nodepilot-agent'
fi

if getent group nodepilot-agent >/dev/null 2>&1; then
    mark_found 'group: nodepilot-agent'
else
    mark_ok 'group: nodepilot-agent'
fi

section summary
if [ "$failures" -eq 0 ]; then
    printf 'Cleanup verification passed.\n'
    exit 0
fi

printf 'Cleanup verification failed with %s remaining artifact(s).\n' "$failures"
printf 'Cleanup verification found %s remaining artifact(s).\n' "$failures" >&2
exit 1
SCRIPT;
    }
}
