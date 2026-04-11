<?php

namespace Tests\Feature;

use App\Domain\Operations\ApplicationOperationsMonitor;
use App\Jobs\RefreshRuntimeTelemetryJob;
use App\Jobs\RefreshServerStatusJob;
use App\Models\Server;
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
            'payload' => $this->payloadFor(new RefreshServerStatusJob($this->createServer(
                name: 'Queue Target',
                slug: 'queue-target',
                host: '203.0.113.10',
            ))),
            'attempts' => 1,
            'reserved_at' => null,
            'available_at' => now()->timestamp,
            'created_at' => now()->subMinutes(10)->timestamp,
        ]);

        $failedServer = $this->createServer(
            name: 'Failed Target',
            slug: 'failed-target',
            host: '203.0.113.20',
        );

        DB::table('failed_jobs')->insert([
            'uuid' => Uuid::uuid4()->toString(),
            'connection' => 'database',
            'queue' => 'default',
            'payload' => $this->payloadFor(new RefreshRuntimeTelemetryJob($failedServer)),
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
        $this->assertSame('Refresh Server Status', $snapshot['metrics']['ready_job_entries'][0]['job_label']);
        $this->assertSame('Queue Target', $snapshot['metrics']['ready_job_entries'][0]['server']['name']);
        $this->assertSame('Refresh Runtime Telemetry', $snapshot['metrics']['failed_job_entries'][0]['job_label']);
        $this->assertSame('Failed Target', $snapshot['metrics']['failed_job_entries'][0]['server']['name']);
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
            'payload' => $this->payloadFor(new RefreshServerStatusJob($this->createServer(
                name: 'Historical Target',
                slug: 'historical-target',
                host: '203.0.113.25',
            ))),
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
            'payload' => $this->payloadFor(new RefreshServerStatusJob($this->createServer(
                name: 'Delayed Target',
                slug: 'delayed-target',
                host: '203.0.113.30',
            ))),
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
        $this->assertSame('Delayed Target', $snapshot['metrics']['delayed_job_entries'][0]['server']['name']);
        $this->assertSame('Healthy', $snapshot['background_refresh_signal']['label']);
    }

    public function test_snapshot_reports_an_idle_queue_without_implying_a_backlog(): void
    {
        Carbon::setTestNow('2026-04-08 12:00:00');
        config()->set('nodepilot.operations.services.queue.heartbeat_key', 'testing:operations:queue:heartbeat:idle');
        config()->set('nodepilot.operations.services.scheduler.heartbeat_key', 'testing:operations:scheduler:heartbeat:idle');

        Cache::put(
            (string) config('nodepilot.operations.services.queue.heartbeat_key'),
            now()->subMinutes(5)->toIso8601String(),
            now()->addDay(),
        );

        Cache::put(
            (string) config('nodepilot.operations.services.scheduler.heartbeat_key'),
            now()->subSeconds(20)->toIso8601String(),
            now()->addDay(),
        );

        $snapshot = app(ApplicationOperationsMonitor::class)->snapshot();

        $queueService = collect($snapshot['services'])->firstWhere('key', 'queue');

        $this->assertIsArray($queueService);
        $this->assertSame('Idle', $queueService['health']['label']);
        $this->assertSame('Idle for 300s with no queued jobs', $queueService['heartbeat_freshness']);
        $this->assertSame(0, $snapshot['metrics']['ready_jobs']);
        $this->assertSame(0, $snapshot['metrics']['delayed_jobs']);
        $this->assertSame(0, $snapshot['metrics']['in_flight_jobs']);
        $this->assertSame('Healthy', $snapshot['background_refresh_signal']['label']);
    }

    public function test_snapshot_includes_all_visible_ready_and_failed_jobs_not_just_five(): void
    {
        Carbon::setTestNow('2026-04-08 12:00:00');
        config()->set('nodepilot.operations.services.queue.heartbeat_key', 'testing:operations:queue:heartbeat:full-list');
        config()->set('nodepilot.operations.services.scheduler.heartbeat_key', 'testing:operations:scheduler:heartbeat:full-list');

        Cache::put(
            (string) config('nodepilot.operations.services.queue.heartbeat_key'),
            now()->subSeconds(20)->toIso8601String(),
            now()->addDay(),
        );

        Cache::put(
            (string) config('nodepilot.operations.services.scheduler.heartbeat_key'),
            now()->subSeconds(15)->toIso8601String(),
            now()->addDay(),
        );

        for ($index = 1; $index <= 13; $index++) {
            DB::table('jobs')->insert([
                'queue' => 'default',
                'payload' => $this->payloadFor(new RefreshServerStatusJob($this->createServer(
                    name: sprintf('Ready Target %d', $index),
                    slug: sprintf('ready-target-%d', $index),
                    host: sprintf('203.0.113.%d', $index),
                ))),
                'attempts' => 1,
                'reserved_at' => null,
                'available_at' => now()->timestamp,
                'created_at' => now()->subMinutes($index)->timestamp,
            ]);
        }

        for ($index = 1; $index <= 7; $index++) {
            DB::table('failed_jobs')->insert([
                'uuid' => Uuid::uuid4()->toString(),
                'connection' => 'database',
                'queue' => 'default',
                'payload' => $this->payloadFor(new RefreshServerStatusJob($this->createServer(
                    name: sprintf('Failed Target %d', $index),
                    slug: sprintf('failed-target-%d', $index),
                    host: sprintf('198.51.100.%d', $index),
                ))),
                'exception' => sprintf('Failure %d', $index),
                'failed_at' => now()->subMinutes($index),
            ]);
        }

        $snapshot = app(ApplicationOperationsMonitor::class)->snapshot();

        $this->assertCount(13, $snapshot['metrics']['ready_job_entries']);
        $this->assertCount(7, $snapshot['metrics']['failed_job_entries']);
        $this->assertSame('Ready Target 13', $snapshot['metrics']['ready_job_entries'][0]['server']['name']);
        $this->assertSame('Ready Target 1', $snapshot['metrics']['ready_job_entries'][12]['server']['name']);
    }

    private function payloadFor(object $job): string
    {
        return (string) json_encode([
            'uuid' => Uuid::uuid4()->toString(),
            'displayName' => $job::class,
            'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
            'data' => [
                'commandName' => $job::class,
                'command' => serialize($job),
            ],
        ]);
    }

    private function createServer(string $name, string $slug, string $host): Server
    {
        return Server::create([
            'name' => $name,
            'slug' => $slug,
            'host' => $host,
            'ssh_user' => 'root',
            'environment' => 'testing',
        ]);
    }
}
