<?php

namespace App\Domain\Ssh;

use App\Models\Server;
use App\Models\ServerAction;
use App\Models\User;
use Illuminate\Support\Facades\File;

class InstallRuntimeTelemetryAgentService
{
    public function __construct(private readonly SshExecutionService $executionService) {}

    public function execute(
        Server $server,
        ?User $user = null,
        int $intervalSeconds = 60,
        bool $performPackageUpgrade = false,
        ?ServerAction $serverAction = null,
    ): SshExecutionResult
    {
        if ($server->runtime_telemetry_transport !== 'push') {
            throw new InstallRuntimeTelemetryAgentException('The runtime telemetry push agent can only be installed for push-enabled servers.');
        }

        if ($server->ssh_user !== 'root') {
            throw new InstallRuntimeTelemetryAgentException('The runtime telemetry push agent installer currently requires the server SSH user to be root.');
        }

        $token = $server->runtime_telemetry_token;

        if (! is_string($token) || trim($token) === '') {
            throw new InstallRuntimeTelemetryAgentException('The runtime telemetry ingest token is missing on this server.');
        }

        $baseUrl = $this->nodepilotBaseUrl();

        if ($baseUrl === '') {
            throw new InstallRuntimeTelemetryAgentException('The runtime telemetry public URL is not configured. Set NODEPILOT_RUNTIME_TELEMETRY_PUBLIC_URL first.');
        }

        $result = $this->executionService->execute(
            $user,
            $server,
            new InstallRuntimeTelemetryAgentCommand(
                server: $server,
                nodepilotBaseUrl: $baseUrl,
                ingestToken: $token,
                intervalSeconds: $intervalSeconds,
                performPackageUpgrade: $performPackageUpgrade,
                agentScript: $this->bundleFile('scripts/runtime-telemetry-agent/nodepilot-runtime-telemetry-agent.py'),
                serviceUnit: $this->bundleFile('scripts/runtime-telemetry-agent/nodepilot-runtime-telemetry-agent.service'),
                installScript: $this->bundleFile('scripts/runtime-telemetry-agent/install.sh'),
            ),
            $serverAction,
        );

        if (! $result->succeeded()) {
            $message = trim($result->errorOutput) !== ''
                ? trim($result->errorOutput)
                : sprintf('The runtime telemetry push agent installation failed with exit code %d.', $result->exitCode);

            throw new InstallRuntimeTelemetryAgentException($message);
        }

        return $result;
    }

    private function nodepilotBaseUrl(): string
    {
        $configured = config('nodepilot.runtime_telemetry.public_base_url');

        if (is_string($configured) && trim($configured) !== '') {
            return rtrim(trim($configured), '/');
        }

        $appUrl = config('app.url');

        if (is_string($appUrl) && trim($appUrl) !== '' && trim($appUrl) !== 'http://localhost') {
            return rtrim(trim($appUrl), '/');
        }

        return '';
    }

    private function bundleFile(string $path): string
    {
        $absolutePath = base_path($path);

        if (! File::exists($absolutePath)) {
            throw new InstallRuntimeTelemetryAgentException(sprintf('The runtime telemetry agent bundle file [%s] is missing.', $path));
        }

        return File::get($absolutePath);
    }
}