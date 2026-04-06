<?php

namespace App\Jobs;

use App\Domain\Ssh\RefreshRuntimeTelemetryService;
use App\Models\Server;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\SerializesModels;

class RefreshRuntimeTelemetryJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable;
    use Queueable;
    use SerializesModels;

    public int $uniqueFor = 120;

    public function __construct(
        public Server $server,
        public ?User $user = null,
    ) {}

    public function handle(RefreshRuntimeTelemetryService $refreshRuntimeTelemetry): void
    {
        $refreshRuntimeTelemetry->refresh($this->server, $this->user);
    }

    public function uniqueId(): string
    {
        return sprintf('server-runtime-telemetry-refresh:%d', $this->server->id);
    }
}