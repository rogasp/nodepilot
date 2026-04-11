<?php

namespace App\Domain\Ssh;

use App\Models\Server;
use App\Models\User;

class UninstallRuntimeTelemetryAgentService
{
    public function __construct(private readonly SshExecutionService $executionService) {}

    public function execute(Server $server, ?User $user = null): SshExecutionResult
    {
        if ($server->runtime_telemetry_transport !== 'push') {
            throw new UninstallRuntimeTelemetryAgentException('The runtime telemetry push agent can only be uninstalled for push-enabled servers.');
        }

        if ($server->ssh_user !== 'root') {
            throw new UninstallRuntimeTelemetryAgentException('The runtime telemetry push agent uninstall currently requires the server SSH user to be root.');
        }

        $result = $this->executionService->execute(
            $user,
            $server,
            new UninstallRuntimeTelemetryAgentCommand($server),
        );

        if (! $result->succeeded()) {
            $message = trim($result->errorOutput) !== ''
                ? trim($result->errorOutput)
                : sprintf('The runtime telemetry push agent uninstall failed with exit code %d.', $result->exitCode);

            throw new UninstallRuntimeTelemetryAgentException($message);
        }

        return $result;
    }
}
