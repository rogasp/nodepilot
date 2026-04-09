<?php

namespace App\Jobs;

use App\Domain\Ssh\InstallRuntimeTelemetryAgentService;
use App\Domain\Ssh\TransientSshFailureDetector;
use App\Models\Server;
use App\Models\ServerAction;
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
        public ?int $serverActionId = null,
    ) {}

    public function handle(InstallRuntimeTelemetryAgentService $installRuntimeTelemetryAgent): void
    {
        if (! $this->server->is_active) {
            return;
        }

        $serverAction = $this->resolveServerAction();

        if ($serverAction instanceof ServerAction) {
            $serverAction = app(\App\Domain\Actions\AuditLogService::class)->markRunning($serverAction);
            app(\App\Domain\Actions\AuditLogService::class)->appendOutput(
                $serverAction,
                sprintf("[%s] Bootstrap attempt %d started.\n", now()->format('Y-m-d H:i:s'), $this->attempts())
            );
        }

        try {
            $installRuntimeTelemetryAgent->execute(
                $this->server,
                $this->user,
                performPackageUpgrade: $this->performPackageUpgrade,
                serverAction: $serverAction,
            );

            $this->markManaged();
        } catch (Throwable $exception) {
            $this->handleInstallFailure($exception, $serverAction);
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

    private function handleInstallFailure(Throwable $exception, ?ServerAction $serverAction = null): void
    {
        if ($this->job instanceof SyncJob) {
            throw $exception;
        }

        if (TransientSshFailureDetector::isTransient($exception)) {
            if ($this->isBootstrapPendingServer()) {
                $delay = $this->bootstrapBackoffSchedule()[$this->attempts() - 1] ?? null;

                if (is_int($delay)) {
                    $this->appendRetryNotice($serverAction, $delay, automatic: true);
                    $this->release($delay);

                    return;
                }

                $this->appendRetryNotice($serverAction, null, automatic: false);
                $this->markBootstrapPending();

                return;
            }

            $delay = $this->transientBackoffSchedule()[$this->attempts() - 1] ?? null;

            if (is_int($delay)) {
                $this->appendRetryNotice($serverAction, $delay, automatic: true);
                $this->release($delay);

                return;
            }
        }

        $this->fail($exception);
    }

    private function resolveServerAction(): ?ServerAction
    {
        if (! is_int($this->serverActionId)) {
            return null;
        }

        return ServerAction::query()
            ->whereKey($this->serverActionId)
            ->whereBelongsTo($this->server)
            ->first();
    }

    private function appendRetryNotice(?ServerAction $serverAction, ?int $delay, bool $automatic): void
    {
        if (! $serverAction instanceof ServerAction) {
            return;
        }

        $auditLog = app(\App\Domain\Actions\AuditLogService::class);

        $auditLog->markPending($serverAction);
        $auditLog->appendOutput(
            $serverAction,
            $automatic
                ? sprintf("[%s] SSH not reachable yet. Retry scheduled in %d seconds.\n", now()->format('Y-m-d H:i:s'), $delay)
                : sprintf("[%s] Automatic retries paused after %d attempts. Manual retry is required.\n", now()->format('Y-m-d H:i:s'), $this->attempts())
        );
    }
}