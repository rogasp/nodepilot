<?php

namespace App\Jobs;

use App\Domain\Ssh\InstallRuntimeTelemetryAgentService;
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

class InstallRuntimeTelemetryAgentJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $uniqueFor = 900;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public Server $server,
        public ?User $user = null,
        public bool $performPackageUpgrade = true,
    ) {}

    public function handle(InstallRuntimeTelemetryAgentService $installRuntimeTelemetryAgent): void
    {
        if (! $this->server->is_active) {
            return;
        }

        try {
            $installRuntimeTelemetryAgent->execute(
                $this->server,
                $this->user,
                performPackageUpgrade: $this->performPackageUpgrade,
            );
        } catch (Throwable $exception) {
            $this->handleInstallFailure($exception);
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
                ->expireAfter(180),
        ];
    }

    public function uniqueId(): string
    {
        return sprintf('server-runtime-telemetry-install:%d', $this->server->id);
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
        return [30, 120, 300];
    }

    private function handleInstallFailure(Throwable $exception): void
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