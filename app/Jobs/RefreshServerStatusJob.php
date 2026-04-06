<?php

namespace App\Jobs;

use App\Domain\Ssh\RefreshServerStatusService;
use App\Models\Server;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\SerializesModels;

class RefreshServerStatusJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable;
    use Queueable;
    use SerializesModels;

    public int $uniqueFor = 600;

    public function __construct(
        public Server $server,
        public ?User $user = null,
    ) {}

    public function handle(RefreshServerStatusService $refreshServerStatus): void
    {
        $refreshServerStatus->refresh($this->server, $this->user);
    }

    public function uniqueId(): string
    {
        return sprintf('server-status-refresh:%d', $this->server->id);
    }
}
