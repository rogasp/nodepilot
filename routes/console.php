<?php

use App\Domain\Ssh\ProbeMeasurementService;
use App\Jobs\RefreshRuntimeTelemetryJob;
use App\Jobs\RefreshServerStatusJob;
use App\Models\Server;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('nodepilot:dispatch-background-refresh', function (CacheRepository $cache): int {
    $cache->put(
        (string) config('nodepilot.operations.services.scheduler.heartbeat_key'),
        now()->toIso8601String(),
        now()->addDay(),
    );

    $servers = Server::query()
        ->where('is_active', true)
        ->orderBy('id')
        ->get();

    $dispatched = 0;
    $skipped = 0;

    $uniqueLock = new UniqueLock($cache);

    foreach ($servers as $server) {
        $job = new RefreshServerStatusJob($server, null);

        if (! $cache->lock(UniqueLock::getKey($job), 1)->get()) {
            $skipped++;

            continue;
        }

        $uniqueLock->release($job);

        RefreshServerStatusJob::dispatch($server, null);
        $dispatched++;
    }

    $this->info(sprintf(
        'Dispatched background refresh jobs for %d active server%s.',
        $dispatched,
        $dispatched === 1 ? '' : 's',
    ));

    if ($skipped > 0) {
        $this->warn(sprintf(
            'Skipped %d server%s because a background refresh job lock already exists.',
            $skipped,
            $skipped === 1 ? '' : 's',
        ));
    }

    return self::SUCCESS;
})->purpose('Dispatch background status refresh jobs for active servers');

Artisan::command('nodepilot:dispatch-runtime-telemetry-refresh', function (CacheRepository $cache): int {
    $cache->put(
        (string) config('nodepilot.operations.services.scheduler.heartbeat_key'),
        now()->toIso8601String(),
        now()->addDay(),
    );

    $servers = Server::query()
        ->where('is_active', true)
        ->where('runtime_telemetry_transport', '!=', 'push')
        ->orderBy('id')
        ->get();

    $dispatched = 0;
    $skipped = 0;

    $uniqueLock = new UniqueLock($cache);

    foreach ($servers as $server) {
        $job = new RefreshRuntimeTelemetryJob($server, null);

        if (! $cache->lock(UniqueLock::getKey($job), 1)->get()) {
            $skipped++;

            continue;
        }

        $uniqueLock->release($job);

        RefreshRuntimeTelemetryJob::dispatch($server, null);
        $dispatched++;
    }

    $this->info(sprintf(
        'Dispatched runtime telemetry refresh jobs for %d active server%s.',
        $dispatched,
        $dispatched === 1 ? '' : 's',
    ));

    if ($skipped > 0) {
        $this->warn(sprintf(
            'Skipped %d server%s because a runtime telemetry job lock already exists.',
            $skipped,
            $skipped === 1 ? '' : 's',
        ));
    }

    return self::SUCCESS;
})->purpose('Dispatch lightweight runtime telemetry refresh jobs for active servers');

Artisan::command('nodepilot:measure-probes {server : Server id or slug} {--iterations=5 : Number of samples per probe} {--with-logs : Include bounded container log measurements when possible}', function (ProbeMeasurementService $measurementService): int {
    $serverArgument = (string) $this->argument('server');
    $iterations = max(1, (int) $this->option('iterations'));

    $server = Server::query()
        ->when(is_numeric($serverArgument), fn ($query) => $query->orWhere('id', (int) $serverArgument))
        ->orWhere('slug', $serverArgument)
        ->first();

    if (! $server instanceof Server) {
        $this->error(sprintf('Could not find a server for [%s].', $serverArgument));

        return self::FAILURE;
    }

    $report = $measurementService->measure(
        $server,
        $iterations,
        (bool) $this->option('with-logs'),
    );

    $this->info(sprintf(
        'Measured SSH probes for %s (%s) with %d iteration%s.',
        $report['server']['name'],
        $report['server']['host'],
        $report['iterations'],
        $report['iterations'] === 1 ? '' : 's',
    ));

    if ($report['log_target'] !== null) {
        $this->line(sprintf('Log sample target: %s', $report['log_target']));
    }

    foreach ($report['probes'] as $probe) {
        $this->newLine();
        $this->comment($probe['label']);
        $this->table(
            ['Iteration', 'Status', 'Measured ms', 'Audit ms', 'Wall ms', 'Error'],
            array_map(static fn (array $sample): array => [
                $sample['iteration'],
                $sample['status'],
                number_format($sample['measured_ms'], 1),
                $sample['audit_ms'] !== null ? number_format($sample['audit_ms'], 1) : '-',
                number_format($sample['wall_ms'], 1),
                $sample['error'] ?? '-',
            ], $probe['samples']),
        );

        $summary = $probe['summary'];

        $this->line(sprintf(
            'Summary (%s): success=%d, failure=%d, min=%s ms, median=%s ms, p95=%s ms, max=%s ms, avg=%s ms',
            $summary['source'],
            $summary['success_count'],
            $summary['failure_count'],
            $summary['min_ms'] !== null ? number_format($summary['min_ms'], 1) : '-',
            $summary['median_ms'] !== null ? number_format($summary['median_ms'], 1) : '-',
            $summary['p95_ms'] !== null ? number_format($summary['p95_ms'], 1) : '-',
            $summary['max_ms'] !== null ? number_format($summary['max_ms'], 1) : '-',
            $summary['avg_ms'] !== null ? number_format($summary['avg_ms'], 1) : '-',
        ));
    }

    $this->newLine();
    $this->comment('Recommendations');

    foreach ($report['recommendations'] as $recommendation) {
        $this->line('- '.$recommendation);
    }

    return self::SUCCESS;
})->purpose('Measure SSH-backed probe duration against a real server');

Schedule::command('nodepilot:dispatch-background-refresh')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

Schedule::command('nodepilot:dispatch-runtime-telemetry-refresh')
    ->everyMinute()
    ->withoutOverlapping();
