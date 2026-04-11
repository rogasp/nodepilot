<?php

namespace App\Domain\Ssh;

use App\Models\Server;

interface CommandTransportDriver extends SshCommandRunner
{
    public function transportName(): string;

    public function supports(Server $server, SshCommand $command): bool;
}
