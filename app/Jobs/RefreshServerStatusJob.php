<?php

namespace App\Jobs;

use App\Domain\Ssh\RefreshJobLifecycleManager;
use App\Domain\Ssh\RefreshServerStatusService;
use App\Domain\Ssh\TransientSshFailureDetector;
use App\Models\Server;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Throwable;

class RefreshServerStatusJob implements ShouldBeUnique, ShouldQueue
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

    public function handle(RefreshServerStatusService $refreshServerStatus, ?RefreshJobLifecycleManager $lifecycle = null): void
    {
        $lifecycle ??= app(RefreshJobLifecycleManager::class);

        if (! $this->server->is_active || $this->server->provisioning_state === 'deleted') {
            return;
        }

        if (! $this->job instanceof SyncJob && ! $lifecycle->canDispatch($this->server->fresh(), RefreshJobLifecycleManager::SUBSYSTEM_STATUS)) {
            return;
        }

        try {
            $refreshServerStatus->refresh($this->server, $this->user);

            if (! $this->job instanceof SyncJob) {
                $lifecycle->recordSuccess($this->server->fresh(), RefreshJobLifecycleManager::SUBSYSTEM_STATUS);
            }
        } catch (Throwable $exception) {
            $this->handleRefreshFailure($exception, $lifecycle);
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

    private function handleRefreshFailure(Throwable $exception, RefreshJobLifecycleManager $lifecycle): void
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

        $lifecycle->recordFailure($this->server->fresh(), RefreshJobLifecycleManager::SUBSYSTEM_STATUS, $exception);

        $this->fail($exception);
    }
}
