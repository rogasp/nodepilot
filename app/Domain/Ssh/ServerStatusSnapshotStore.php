<?php

namespace App\Domain\Ssh;

use App\Models\Server;
use App\Models\ServerStatus;

class ServerStatusSnapshotStore
{
    public function store(Server $server, ServerStatusData $statusData): ServerStatus
    {
        return $server->statuses()->create([
            ...$statusData->toArray(),
            'collected_at' => now(),
        ]);
    }
}
