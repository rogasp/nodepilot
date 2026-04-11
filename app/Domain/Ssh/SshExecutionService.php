<?php

namespace App\Domain\Ssh;

use App\Domain\Actions\AuditLogService;
use App\Models\Server;
use App\Models\ServerAction;
use App\Models\User;
use Throwable;

class SshExecutionService
{
    public function __construct(
        private readonly SshCommandRunner $runner,
        private readonly AuditLogService $auditLog,
    ) {}

    public function execute(?User $user, Server $server, SshCommand $command, ?ServerAction $serverAction = null): SshExecutionResult
    {
        $serverAction = $serverAction instanceof ServerAction
            ? $this->auditLog->markRunning($serverAction)
            : $this->auditLog->start(
                user: $user,
                server: $server,
                actionType: $command->actionType(),
                targetType: $command->targetType(),
                targetName: $command->targetName(),
                parameters: $command->parameters(),
            );

        try {
            $result = $this->runner instanceof ProgressAwareSshCommandRunner
                ? $this->runner->runWithProgress($server, $command, function (string $stream, string $chunk) use ($serverAction): void {
                    if ($stream === 'stderr') {
                        $this->auditLog->appendError($serverAction, $chunk);

                        return;
                    }

                    $this->auditLog->appendOutput($serverAction, $chunk);
                })
                : $this->runner->run($server, $command);
        } catch (Throwable $throwable) {
            if ($this->shouldRemainPending($server, $command, $throwable)) {
                $this->auditLog->markPending($serverAction, $throwable->getMessage());
            } else {
                $this->auditLog->markFailed($serverAction, $throwable->getMessage());
            }

            throw $throwable;
        }

        if ($result->succeeded()) {
            $this->auditLog->markSucceeded($serverAction, $result->output);

            return $result;
        }

        $error = trim($result->errorOutput) !== ''
            ? trim($result->errorOutput)
            : sprintf('SSH command exited with status %d.', $result->exitCode);

        if ($this->shouldRemainPending($server, $command, $error)) {
            $this->auditLog->markPending($serverAction, $error, $result->output);
        } else {
            $this->auditLog->markFailed($serverAction, $error, $result->output);
        }

        return $result;
    }

    private function shouldRemainPending(Server $server, SshCommand $command, Throwable|string $failure): bool
    {
        return $command->actionType() === 'server.install_runtime_telemetry_agent'
            && $server->provisioning_state === 'awaiting_ssh'
            && TransientSshFailureDetector::isTransient($failure);
    }
}
