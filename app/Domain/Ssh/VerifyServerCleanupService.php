<?php

namespace App\Domain\Ssh;

use App\Models\Server;
use App\Models\User;

class VerifyServerCleanupService
{
    public function __construct(private readonly SshExecutionService $executionService) {}

    public function execute(Server $server, ?User $user = null): SshExecutionResult
    {
        $result = $this->executionService->execute(
            $user,
            $server,
            new VerifyServerCleanupCommand($server),
        );

        if (! $result->succeeded()) {
            $message = trim($result->errorOutput) !== ''
                ? trim($result->errorOutput)
                : sprintf('Cleanup verification failed with exit code %d.', $result->exitCode);

            throw new VerifyServerCleanupException($message);
        }

        return $result;
    }
}
