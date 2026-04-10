<?php

namespace App\Jobs;

use App\Domain\Ssh\TransientSshFailureDetector;
use App\Domain\Ssh\RefreshServerStatusService;
use App\Models\Server;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Throwable;

class RefreshServerStatusJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $uniqueFor = 600;

    public int $tries = 3;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public Server $server,
        public ?User $user = null,
    ) {}

    public function handle(RefreshServerStatusService $refreshServerStatus): void
    {
        if (! $this->server->is_active || $this->server->provisioning_state === 'deleted') {
            return;
        }

        try {
            $refreshServerStatus->refresh($this->server, $this->user);
        } catch (Throwable $exception) {
            $this->handleRefreshFailure($exception);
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
        return sprintf('server-status-refresh:%d', $this->server->id);
    }

    private function sharedRefreshLockKey(): string
    {
        return sprintf('server-refresh:%d', $this->server->id);
    }

    /**
     * @return list<int>
     */
    private function transientBackoffSchedule(): array
    {
        return [30, 120];
    }

    private function handleRefreshFailure(Throwable $exception): void
    {
        if ($this->job instanceof SyncJob) {
            throw $exception;
        }

        if (TransientSshFailureDetector::isTransient($exception)) {
            $delay = $this->transientBackoffSchedule()[$this->attempts() - 1] ?? null;

            if (is_int($delay)) {
                $this->release($delay);

                return;
            }
        }

        $this->fail($exception);
    }
}
