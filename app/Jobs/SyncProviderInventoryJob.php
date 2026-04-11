<?php

namespace App\Jobs;

use App\Domain\Provisioning\SyncProviderInventoryService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncProviderInventoryJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $uniqueFor = 120;

    public int $tries = 2;

    public function __construct(public string $providerKey) {}

    public function handle(SyncProviderInventoryService $syncProviderInventory): void
    {
        try {
            $summary = $syncProviderInventory->syncProvider($this->providerKey);

            Log::info('Provider inventory sync completed.', $summary);
        } catch (Throwable $exception) {
            Log::warning('Provider inventory sync failed.', [
                'provider_key' => $this->providerKey,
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

    public function uniqueId(): string
    {
        return sprintf('provider-inventory-sync:%s', $this->providerKey);
    }
}
