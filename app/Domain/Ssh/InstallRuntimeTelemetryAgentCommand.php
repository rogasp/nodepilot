<?php

namespace App\Domain\Ssh;

use App\Models\Server;

final readonly class InstallRuntimeTelemetryAgentCommand implements SshCommand
{
    public function __construct(
        private Server $server,
        private string $nodepilotBaseUrl,
        private string $ingestToken,
        private int $intervalSeconds,
        private bool $performPackageUpgrade,
        private string $agentScript,
        private string $serviceUnit,
        private string $installScript,
    ) {}

    public function transportCapability(): string
    {
        return 'server_bootstrap';
    }

    public function actionType(): string
    {
        return 'server.install_runtime_telemetry_agent';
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
            'profile' => 'runtime_telemetry_agent_install',
            'nodepilot_base_url' => $this->nodepilotBaseUrl,
            'server_slug' => $this->server->slug,
            'interval_seconds' => $this->intervalSeconds,
            'perform_package_upgrade' => $this->performPackageUpgrade,
            'ssh_user' => $this->server->ssh_user,
        ];
    }

    public function timeoutSeconds(): int
    {
        return $this->performPackageUpgrade ? 900 : 180;
    }

    private function script(): string
    {
        return implode("\n", [
            'set -eu',
            'mkdir -p /tmp/nodepilot-runtime-telemetry-agent',
            "cat > /tmp/nodepilot-runtime-telemetry-agent/nodepilot-runtime-telemetry-agent.py <<'NODEPILOT_AGENT_PY'",
            rtrim($this->agentScript, "\n"),
            'NODEPILOT_AGENT_PY',
            "cat > /tmp/nodepilot-runtime-telemetry-agent/nodepilot-runtime-telemetry-agent.service <<'NODEPILOT_AGENT_SERVICE'",
            rtrim($this->serviceUnit, "\n"),
            'NODEPILOT_AGENT_SERVICE',
            "cat > /tmp/nodepilot-runtime-telemetry-agent/install.sh <<'NODEPILOT_AGENT_INSTALL'",
            rtrim($this->installScript, "\n"),
            'NODEPILOT_AGENT_INSTALL',
            'chmod +x /tmp/nodepilot-runtime-telemetry-agent/install.sh /tmp/nodepilot-runtime-telemetry-agent/nodepilot-runtime-telemetry-agent.py',
            'cd /tmp/nodepilot-runtime-telemetry-agent',
            implode(' ', [
                './install.sh',
                '--nodepilot-url '.escapeshellarg($this->nodepilotBaseUrl),
                '--server-slug '.escapeshellarg($this->server->slug),
                '--token '.escapeshellarg($this->ingestToken),
                '--interval '.escapeshellarg((string) $this->intervalSeconds),
                $this->performPackageUpgrade ? '--package-upgrade' : null,
            ]),
        ]);
    }
}
