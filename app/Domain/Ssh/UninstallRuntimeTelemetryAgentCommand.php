<?php

namespace App\Domain\Ssh;

use App\Models\Server;

final readonly class UninstallRuntimeTelemetryAgentCommand implements SshCommand
{
    public function __construct(private Server $server) {}

    public function transportCapability(): string
    {
        return 'server_bootstrap';
    }

    public function actionType(): string
    {
        return 'server.uninstall_runtime_telemetry_agent';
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
            'profile' => 'runtime_telemetry_agent_uninstall',
            'server_slug' => $this->server->slug,
            'ssh_user' => $this->server->ssh_user,
        ];
    }

    public function timeoutSeconds(): int
    {
        return 120;
    }

    private function script(): string
    {
        return implode("\n", [
            'set -eu',
            'AGENT_USER=nodepilot-agent',
            'SERVICE_NAME=nodepilot-runtime-telemetry-agent.service',
            'SERVICE_PATH=/etc/systemd/system/nodepilot-runtime-telemetry-agent.service',
            'ENV_PATH=/etc/nodepilot/runtime-telemetry-agent.env',
            'AGENT_PATH=/opt/nodepilot/bin/nodepilot-runtime-telemetry-agent.py',
            'if command -v systemctl >/dev/null 2>&1; then',
            '  systemctl disable --now "$SERVICE_NAME" >/dev/null 2>&1 || true',
            'fi',
            'rm -f "$SERVICE_PATH" "$ENV_PATH" "$AGENT_PATH"',
            'if command -v systemctl >/dev/null 2>&1; then',
            '  systemctl daemon-reload || true',
            '  systemctl reset-failed "$SERVICE_NAME" >/dev/null 2>&1 || true',
            'fi',
            'rm -rf /tmp/nodepilot-runtime-telemetry-agent',
            'rmdir /opt/nodepilot/bin >/dev/null 2>&1 || true',
            'rmdir /opt/nodepilot >/dev/null 2>&1 || true',
            'rmdir /etc/nodepilot >/dev/null 2>&1 || true',
            'if command -v userdel >/dev/null 2>&1; then',
            '  userdel "$AGENT_USER" >/dev/null 2>&1 || true',
            'fi',
            'if command -v groupdel >/dev/null 2>&1; then',
            '  groupdel "$AGENT_USER" >/dev/null 2>&1 || true',
            'fi',
            'echo "Removed Nodepilot runtime telemetry agent."',
        ]);
    }
}
