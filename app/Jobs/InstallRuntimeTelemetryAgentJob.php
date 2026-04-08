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

    public int $tries = 6;

    public bool $deleteWhenMissingModels = true;

    private const BOOTSTRAP_RETRY_DELAYS = [30, 60, 120, 180, 300];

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

            $this->markManaged();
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

    /**
     * @return list<int>
     */
    private function bootstrapBackoffSchedule(): array
    {
        return self::BOOTSTRAP_RETRY_DELAYS;
    }

    private function isBootstrapPendingServer(): bool
    {
        return Server::query()
            ->whereKey($this->server->getKey())
            ->value('provisioning_state') === 'awaiting_ssh';
    }

    private function markBootstrapPending(): void
    {
        Server::query()
            ->whereKey($this->server->getKey())
            ->update([
                'provisioning_state' => 'bootstrap_pending',
                'last_status' => 'connection_failed',
            ]);
    }

    private function markManaged(): void
    {
        Server::query()
            ->whereKey($this->server->getKey())
            ->update([
                'provisioning_state' => 'managed',
                'managed_at' => now(),
            ]);
    }

    private function handleInstallFailure(Throwable $exception): void
    {
        if ($this->job instanceof SyncJob) {
            throw $exception;
        }

        if (TransientSshFailureDetector::isTransient($exception)) {
            if ($this->isBootstrapPendingServer()) {
                $delay = $this->bootstrapBackoffSchedule()[$this->attempts() - 1] ?? null;

                if (is_int($delay)) {
                    $this->release($delay);

                    return;
                }

                $this->markBootstrapPending();

                return;
            }

            $delay = $this->transientBackoffSchedule()[$this->attempts() - 1] ?? null;

            if (is_int($delay)) {
                $this->release($delay);

                return;
            }
        }

        $this->fail($exception);
    }
}