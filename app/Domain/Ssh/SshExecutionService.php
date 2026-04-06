<?php

namespace App\Domain\Ssh;

use App\Domain\Actions\AuditLogService;
use App\Models\Server;
use App\Models\User;
use Throwable;

class SshExecutionService
{
    public function __construct(
        private readonly SshCommandRunner $runner,
        private readonly AuditLogService $auditLog,
    ) {}

    public function execute(?User $user, Server $server, SshCommand $command): SshExecutionResult
    {
        $serverAction = $this->auditLog->start(
            user: $user,
            server: $server,
            actionType: $command->actionType(),
            targetType: $command->targetType(),
            targetName: $command->targetName(),
            parameters: $command->parameters(),
        );

        try {
            $result = $this->runner->run($server, $command);
        } catch (Throwable $throwable) {
            $this->auditLog->markFailed($serverAction, $throwable->getMessage());

            throw $throwable;
        }

        if ($result->succeeded()) {
            $this->auditLog->markSucceeded($serverAction, $result->output);

            return $result;
        }

        $error = trim($result->errorOutput) !== ''
            ? trim($result->errorOutput)
            : sprintf('SSH command exited with status %d.', $result->exitCode);

        $this->auditLog->markFailed($serverAction, $error, $result->output);

        return $result;
    }
}