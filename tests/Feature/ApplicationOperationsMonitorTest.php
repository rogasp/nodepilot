<?php

namespace Tests\Feature;

use App\Domain\Operations\ApplicationOperationsMonitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use Tests\TestCase;

class ApplicationOperationsMonitorTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_snapshot_distinguishes_degraded_refresh_from_historical_failed_jobs(): void
    {
        Carbon::setTestNow('2026-04-08 12:00:00');
        config()->set('nodepilot.operations.services.queue.heartbeat_key', 'testing:operations:queue:heartbeat');
        config()->set('nodepilot.operations.services.scheduler.heartbeat_key', 'testing:operations:scheduler:heartbeat');

        Cache::put(
            (string) config('nodepilot.operations.services.queue.heartbeat_key'),
            now()->subMinutes(4)->toIso8601String(),
            now()->addDay(),
        );

        Cache::put(
            (string) config('nodepilot.operations.services.scheduler.heartbeat_key'),
            now()->subSeconds(30)->toIso8601String(),
            now()->addDay(),
        );

        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => '{}',
            'attempts' => 1,
            'reserved_at' => null,
            'available_at' => now()->timestamp,
            'created_at' => now()->subMinutes(10)->timestamp,
        ]);

        DB::table('failed_jobs')->insert([
            'uuid' => Uuid::uuid4()->toString(),
            'connection' => 'database',
            'queue' => 'default',
            'payload' => '{}',
            'exception' => 'App\\Jobs\\RefreshServerStatusJob failed with a transient SSH error.',
            'failed_at' => now()->subMinutes(5),
        ]);

        $snapshot = app(ApplicationOperationsMonitor::class)->snapshot();

        $queueService = collect($snapshot['services'])->firstWhere('key', 'queue');
        $schedulerService = collect($snapshot['services'])->firstWhere('key', 'scheduler');

        $this->assertIsArray($queueService);
        $this->assertIsArray($schedulerService);
        $this->assertSame('Degraded', $queueService['health']['label']);
        $this->assertSame('Healthy', $schedulerService['health']['label']);
        $this->assertSame(1, $snapshot['metrics']['ready_jobs']);
        $this->assertSame(0, $snapshot['metrics']['delayed_jobs']);
        $this->assertSame(0, $snapshot['metrics']['in_flight_jobs']);
        $this->assertSame('Active Failures', $snapshot['metrics']['failed_jobs_signal']['label']);
        $this->assertSame('Degraded', $snapshot['background_refresh_signal']['label']);
    }

    public function test_snapshot_marks_failed_jobs_as_historical_when_recent_growth_has_stopped(): void
    {
        Carbon::setTestNow('2026-04-08 12:00:00');
        config()->set('nodepilot.operations.services.queue.heartbeat_key', 'testing:operations:queue:heartbeat:historical');
        config()->set('nodepilot.operations.services.scheduler.heartbeat_key', 'testing:operations:scheduler:heartbeat:historical');

        Cache::put(
            (string) config('nodepilot.operations.services.queue.heartbeat_key'),
            now()->subSeconds(20)->toIso8601String(),
            now()->addDay(),
        );

        Cache::put(
            (string) config('nodepilot.operations.services.scheduler.heartbeat_key'),
            now()->subSeconds(25)->toIso8601String(),
            now()->addDay(),
        );

        DB::table('failed_jobs')->insert([
            'uuid' => Uuid::uuid4()->toString(),
            'connection' => 'database',
            'queue' => 'default',
            'payload' => '{}',
            'exception' => 'Older refresh failure on record.',
            'failed_at' => now()->subHours(3),
        ]);

        $snapshot = app(ApplicationOperationsMonitor::class)->snapshot();

        $this->assertSame('Historical Failures', $snapshot['metrics']['failed_jobs_signal']['label']);
        $this->assertSame('Healthy', $snapshot['background_refresh_signal']['label']);
    }

    public function test_snapshot_does_not_treat_delayed_jobs_as_immediate_backlog(): void
    {
        Carbon::setTestNow('2026-04-08 12:00:00');
        config()->set('nodepilot.operations.services.queue.heartbeat_key', 'testing:operations:queue:heartbeat:delayed');
        config()->set('nodepilot.operations.services.scheduler.heartbeat_key', 'testing:operations:scheduler:heartbeat:delayed');

        Cache::put(
            (string) config('nodepilot.operations.services.queue.heartbeat_key'),
            now()->subMinutes(4)->toIso8601String(),
            now()->addDay(),
        );

        Cache::put(
            (string) config('nodepilot.operations.services.scheduler.heartbeat_key'),
            now()->subSeconds(20)->toIso8601String(),
            now()->addDay(),
        );

        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => '{}',
            'attempts' => 1,
            'reserved_at' => null,
            'available_at' => now()->addMinutes(10)->timestamp,
            'created_at' => now()->timestamp,
        ]);

        $snapshot = app(ApplicationOperationsMonitor::class)->snapshot();

        $queueService = collect($snapshot['services'])->firstWhere('key', 'queue');

        $this->assertIsArray($queueService);
        $this->assertSame('Idle', $queueService['health']['label']);
        $this->assertSame(0, $snapshot['metrics']['ready_jobs']);
        $this->assertSame(1, $snapshot['metrics']['delayed_jobs']);
        $this->assertSame(0, $snapshot['metrics']['in_flight_jobs']);
        $this->assertSame('Healthy', $snapshot['background_refresh_signal']['label']);
    }
}