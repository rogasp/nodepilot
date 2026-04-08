<?php

namespace App\Jobs;

use App\Domain\Ssh\RefreshRuntimeTelemetryService;
use App\Models\Server;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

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
        try {
            $refreshRuntimeTelemetry->refresh($this->server, $this->user);
        } finally {
            Cache::put(
                (string) config('nodepilot.operations.services.queue.heartbeat_key'),
                now()->toIso8601String(),
                now()->addDay(),
            );

            Cache::put(
                (string) config('nodepilot.operations.services.queue.heartbeat_job_key'),
                self::class,
                now()->addDay(),
            );
        }
    }

    /**
     * @return array<int, WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping($this->sharedRefreshLockKey()))
                ->shared()
                ->releaseAfter(15)
                ->expireAfter(120),
        ];
    }

    public function uniqueId(): string
    {
        return sprintf('server-runtime-telemetry-refresh:%d', $this->server->id);
    }

    private function sharedRefreshLockKey(): string
    {
        return sprintf('server-refresh:%d', $this->server->id);
    }
}