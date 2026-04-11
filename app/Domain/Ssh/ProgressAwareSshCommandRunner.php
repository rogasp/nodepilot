<?php

namespace App\Domain\Ssh;

use App\Models\Server;

interface ProgressAwareSshCommandRunner
{
    /**
     * @param  callable(string, string): void  $onProgress
     */
    public function runWithProgress(Server $server, SshCommand $command, callable $onProgress): SshExecutionResult;
}
