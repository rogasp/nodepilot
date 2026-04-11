<?php

namespace App\Domain\Ssh;

use App\Models\Server;

interface SshCommandRunner
{
    public function run(Server $server, SshCommand $command): SshExecutionResult;
}
