<?php

namespace App\Jobs;

use App\Domain\Provisioning\RefreshProviderMetadataService;
use App\Models\Server;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class RefreshProviderMetadataJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $uniqueFor = 86400;

    public int $tries = 2;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Server $server) {}

    public function handle(RefreshProviderMetadataService $refreshProviderMetadata): void
    {
        if (! $this->server->is_active) {
            return;
        }

        try {
            $refreshProviderMetadata->refresh($this->server);
        } catch (Throwable $exception) {
            Log::warning('Provider metadata refresh failed.', [
                'server_id' => $this->server->getKey(),
                'provider_key' => $this->server->provisioning_source,
                'provider_server_id' => $this->server->provider_server_id,
                'exception_class' => $exception::class,
                'exception_message' => $exception->getMessage(),
            ]);

            throw $exception;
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
        return sprintf('server-provider-metadata-refresh:%d', $this->server->id);
    }

    private function sharedRefreshLockKey(): string
    {
        return sprintf('server-provider-metadata-refresh:%d', $this->server->id);
    }
}
