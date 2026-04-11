<?php

namespace App\Domain\Operations;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;

class ApplicationOperationsMonitor
{
    public function __construct(
        private readonly QueueJobInspector $queueJobInspector,
    ) {}

    public function snapshot(): array
    {
        $compose = $this->composeSnapshot();
        $metrics = $this->queueMetrics();

        $services = collect((array) config('nodepilot.operations.services', []))
            ->map(function (array $serviceConfig, string $serviceKey) use ($compose, $metrics): array {
                $composeService = (string) ($serviceConfig['compose_service'] ?? $serviceKey);
                $composeState = $compose['services'][$composeService] ?? null;
                $heartbeatAt = $this->heartbeatAt((string) ($serviceConfig['heartbeat_key'] ?? ''));
                $healthyWithinSeconds = (int) ($serviceConfig['healthy_within_seconds'] ?? 120);

                return [
                    'key' => $serviceKey,
                    'label' => (string) ($serviceConfig['label'] ?? str($serviceKey)->replace('_', ' ')->title()->value()),
                    'compose_service' => $composeService,
                    'heartbeat_at' => $heartbeatAt?->timezone((string) config('app.timezone', 'UTC'))->format('Y-m-d H:i:s'),
                    'heartbeat_freshness' => $this->heartbeatFreshness($heartbeatAt, $healthyWithinSeconds, $serviceKey, $metrics),
                    'compose_state' => Arr::get($composeState, 'State', 'unavailable'),
                    'compose_status' => Arr::get($composeState, 'Status', $compose['control_available'] ? 'Not found in compose status' : 'Docker Compose control unavailable from the app runtime'),
                    'health' => $this->serviceHealth($serviceKey, $heartbeatAt, $healthyWithinSeconds, $composeState, $metrics),
                    'manual_start_command' => sprintf('docker compose up -d %s', $composeService),
                    'manual_restart_command' => sprintf('docker compose restart %s', $composeService),
                    'manual_stop_command' => sprintf('docker compose stop %s', $composeService),
                    'manual_logs_command' => sprintf('docker compose logs --timestamps --tail %d %s', max(10, (int) config('nodepilot.operations.log_tail_lines', 200)), $composeService),
                ];
            })
            ->values()
            ->all();

        $failedJobsSignal = $this->failedJobsSignal($metrics);
        $backgroundRefreshSignal = $this->backgroundRefreshSignal($services, $failedJobsSignal);

        $metrics['failed_jobs_signal'] = $failedJobsSignal;

        return [
            'services' => $services,
            'metrics' => $metrics,
            'alerts' => $this->alerts($services, $metrics, $compose, $backgroundRefreshSignal),
            'background_refresh_signal' => $backgroundRefreshSignal,
            'compose_control_available' => $compose['control_available'],
            'compose_error' => $compose['error'],
            'updated_at' => now()->timezone((string) config('app.timezone', 'UTC'))->format('Y-m-d H:i:s'),
        ];
    }

    public function start(string $serviceKey): void
    {
        $composeService = $this->composeServiceName($serviceKey);

        $this->runComposeCommand(['up', '-d', $composeService]);
    }

    public function restart(string $serviceKey): void
    {
        $composeService = $this->composeServiceName($serviceKey);

        $this->runComposeCommand(['restart', $composeService]);
    }

    public function stop(string $serviceKey): void
    {
        $composeService = $this->composeServiceName($serviceKey);

        $this->runComposeCommand(['stop', $composeService]);
    }

    /**
     * @return array{service_key:string,label:string,compose_service:string,lines:array<int, string>,fetched_at:string,manual_logs_command:string}
     */
    public function serviceLogs(string $serviceKey): array
    {
        $config = config(sprintf('nodepilot.operations.services.%s', $serviceKey));

        if (! is_array($config)) {
            throw new RuntimeException(sprintf('Unknown managed application service [%s].', $serviceKey));
        }

        $composeService = $this->composeServiceName($serviceKey);
        $tailLines = max(10, (int) config('nodepilot.operations.log_tail_lines', 200));
        $output = $this->runComposeCommand([
            'logs',
            '--timestamps',
            '--no-color',
            '--tail',
            (string) $tailLines,
            $composeService,
        ]);

        return [
            'service_key' => $serviceKey,
            'label' => (string) ($config['label'] ?? str($serviceKey)->replace('_', ' ')->title()->value()),
            'compose_service' => $composeService,
            'lines' => collect(preg_split('/\r?\n/', trim($output)) ?: [])
                ->filter(fn (string $line): bool => trim($line) !== '')
                ->values()
                ->all(),
            'fetched_at' => now()->timezone((string) config('app.timezone', 'UTC'))->format('Y-m-d H:i:s'),
            'manual_logs_command' => sprintf('docker compose logs --timestamps --tail %d %s', $tailLines, $composeService),
        ];
    }

    private function queueMetrics(): array
    {
        $nowTimestamp = now()->timestamp;
        $queuedJobs = (int) DB::table('jobs')->count();
        $readyJobs = (int) DB::table('jobs')
            ->whereNull('reserved_at')
            ->where('available_at', '<=', $nowTimestamp)
            ->count();
        $delayedJobs = (int) DB::table('jobs')
            ->whereNull('reserved_at')
            ->where('available_at', '>', $nowTimestamp)
            ->count();
        $inFlightJobs = (int) DB::table('jobs')
            ->whereNotNull('reserved_at')
            ->count();
        $failedJobs = (int) DB::table('failed_jobs')->count();
        $uniqueLocks = (int) DB::table('cache_locks')
            ->where('key', 'like', 'laravel-cache-laravel_unique_job:%')
            ->count();

        $oldestQueuedTimestamp = DB::table('jobs')
            ->whereNull('reserved_at')
            ->where('available_at', '<=', $nowTimestamp)
            ->min('created_at');
        $nextDelayedTimestamp = DB::table('jobs')
            ->whereNull('reserved_at')
            ->where('available_at', '>', $nowTimestamp)
            ->min('available_at');
        $latestFailed = DB::table('failed_jobs')
            ->select(['uuid', 'failed_at', 'exception'])
            ->orderByDesc('failed_at')
            ->first();
        $latestFailedAt = is_string($latestFailed?->failed_at)
            ? Carbon::parse($latestFailed->failed_at)
            : null;

        return [
            'queued_jobs' => $queuedJobs,
            'ready_jobs' => $readyJobs,
            'delayed_jobs' => $delayedJobs,
            'in_flight_jobs' => $inFlightJobs,
            'ready_job_entries' => $this->inspectQueuedJobs('ready', $nowTimestamp),
            'delayed_job_entries' => $this->inspectQueuedJobs('delayed', $nowTimestamp),
            'in_flight_job_entries' => $this->inspectQueuedJobs('in_flight', $nowTimestamp),
            'failed_job_entries' => $this->inspectFailedJobs(),
            'failed_jobs' => $failedJobs,
            'unique_locks' => $uniqueLocks,
            'oldest_queued_at' => is_numeric($oldestQueuedTimestamp)
                ? Carbon::createFromTimestamp((int) $oldestQueuedTimestamp)->timezone((string) config('app.timezone', 'UTC'))->format('Y-m-d H:i:s')
                : null,
            'next_delayed_at' => is_numeric($nextDelayedTimestamp)
                ? Carbon::createFromTimestamp((int) $nextDelayedTimestamp)->timezone((string) config('app.timezone', 'UTC'))->format('Y-m-d H:i:s')
                : null,
            'queue_last_job_type' => Cache::get((string) config('nodepilot.operations.services.queue.heartbeat_job_key')),
            'latest_failed_at' => $latestFailedAt?->timezone((string) config('app.timezone', 'UTC'))->format('Y-m-d H:i:s'),
            'latest_failed_age_seconds' => $latestFailedAt?->diffInSeconds(now(), true),
            'latest_failed_summary' => is_string($latestFailed?->exception)
                ? str($latestFailed->exception)->squish()->limit(180)->value()
                : null,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function inspectQueuedJobs(string $status, int $nowTimestamp): array
    {
        $query = DB::table('jobs')
            ->select(['id', 'queue', 'payload', 'attempts', 'reserved_at', 'available_at', 'created_at']);

        match ($status) {
            'ready' => $query
                ->whereNull('reserved_at')
                ->where('available_at', '<=', $nowTimestamp)
                ->orderBy('created_at'),
            'delayed' => $query
                ->whereNull('reserved_at')
                ->where('available_at', '>', $nowTimestamp)
                ->orderBy('available_at'),
            'in_flight' => $query
                ->whereNotNull('reserved_at')
                ->orderByDesc('reserved_at'),
            default => $query->whereRaw('1 = 0'),
        };

        return $query
            ->get()
            ->map(fn (object $job): array => $this->queueJobInspector->inspectQueuedJob($job, $status))
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function inspectFailedJobs(): array
    {
        return DB::table('failed_jobs')
            ->select(['id', 'uuid', 'queue', 'payload', 'exception', 'failed_at'])
            ->orderByDesc('failed_at')
            ->get()
            ->map(fn (object $job): array => $this->queueJobInspector->inspectFailedJob($job))
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @return array{label:string,color:string,message:string}
     */
    private function failedJobsSignal(array $metrics): array
    {
        $failedJobs = (int) ($metrics['failed_jobs'] ?? 0);
        $latestFailureAgeSeconds = is_numeric($metrics['latest_failed_age_seconds'] ?? null)
            ? (int) $metrics['latest_failed_age_seconds']
            : null;

        if ($failedJobs === 0) {
            return [
                'label' => 'Clean',
                'color' => 'success',
                'message' => 'No failed jobs are currently recorded.',
            ];
        }

        if ($latestFailureAgeSeconds !== null && $latestFailureAgeSeconds <= 900) {
            return [
                'label' => $failedJobs >= 3 ? 'Growing Failures' : 'Active Failures',
                'color' => 'danger',
                'message' => 'Recent failed jobs are still being recorded. Restarting workers may help if heartbeats are stale, otherwise inspect the latest failure summary.',
            ];
        }

        return [
            'label' => 'Historical Failures',
            'color' => 'warning',
            'message' => 'Failed jobs remain on record, but the latest failure is not recent. Cleanup or review may still be needed.',
        ];
    }

    private function composeSnapshot(): array
    {
        try {
            $output = $this->runComposeCommand(['ps', '--all', '--format', 'json']);
        } catch (RuntimeException $exception) {
            return [
                'control_available' => false,
                'error' => $exception->getMessage(),
                'services' => [],
            ];
        }

        $services = collect($this->decodeComposePsOutput($output))
            ->filter(fn (array $service): bool => isset($service['Service']))
            ->mapWithKeys(fn (array $service): array => [(string) $service['Service'] => $service])
            ->all();

        return [
            'control_available' => true,
            'error' => null,
            'services' => $services,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function decodeComposePsOutput(string $output): array
    {
        $trimmed = trim($output);

        if ($trimmed === '') {
            return [];
        }

        $decoded = json_decode($trimmed, true);

        if (is_array($decoded)) {
            if (array_is_list($decoded)) {
                return array_values(array_filter($decoded, 'is_array'));
            }

            return [$decoded];
        }

        return collect(preg_split('/\r?\n/', $trimmed) ?: [])
            ->map(static fn (string $line): mixed => json_decode($line, true))
            ->filter(static fn (mixed $decoded): bool => is_array($decoded))
            ->values()
            ->all();
    }

    private function heartbeatAt(string $cacheKey): ?CarbonInterface
    {
        $value = Cache::get($cacheKey);

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return Carbon::parse($value);
    }

    private function heartbeatFreshness(?CarbonInterface $heartbeatAt, int $healthyWithinSeconds, string $serviceKey, array $metrics): string
    {
        if ($heartbeatAt === null) {
            return 'No heartbeat recorded yet';
        }

        $age = $heartbeatAt->diffInSeconds(now(), true);

        if ($age <= $healthyWithinSeconds) {
            return sprintf('Heartbeat %ds ago', $age);
        }

        if ($serviceKey === 'queue'
            && (int) ($metrics['ready_jobs'] ?? 0) === 0
            && (int) ($metrics['delayed_jobs'] ?? 0) === 0
            && (int) ($metrics['in_flight_jobs'] ?? 0) === 0) {
            return sprintf('Idle for %ds with no queued jobs', $age);
        }

        if ($serviceKey === 'queue' && ($metrics['ready_jobs'] ?? 0) > 0) {
            return sprintf('No queue heartbeat for %ds while jobs are queued', $age);
        }

        if ($serviceKey === 'queue' && ($metrics['delayed_jobs'] ?? 0) > 0) {
            return sprintf('No fresh queue heartbeat, but %d delayed job%s are scheduled for future execution', (int) $metrics['delayed_jobs'], (int) $metrics['delayed_jobs'] === 1 ? '' : 's');
        }

        return sprintf('Last heartbeat %ds ago', $age);
    }

    /**
     * @param  array<string, mixed>|null  $composeState
     * @return array{label:string,color:string}
     */
    private function serviceHealth(string $serviceKey, ?CarbonInterface $heartbeatAt, int $healthyWithinSeconds, ?array $composeState, array $metrics): array
    {
        $composeRunning = is_array($composeState)
            ? ((string) ($composeState['State'] ?? '')) === 'running'
            : null;
        $heartbeatAge = $heartbeatAt !== null ? $heartbeatAt->diffInSeconds(now(), true) : null;

        if ($composeRunning === false) {
            return ['label' => 'Down', 'color' => 'danger'];
        }

        if ($heartbeatAge !== null && $heartbeatAge <= $healthyWithinSeconds) {
            return ['label' => 'Healthy', 'color' => 'success'];
        }

        if ($serviceKey === 'queue' && ($metrics['ready_jobs'] ?? 0) > 0) {
            return ['label' => 'Degraded', 'color' => 'danger'];
        }

        if ($serviceKey === 'scheduler' && $heartbeatAge !== null && $heartbeatAge > $healthyWithinSeconds) {
            return ['label' => 'Degraded', 'color' => 'warning'];
        }

        if ($serviceKey === 'queue'
            && $heartbeatAge !== null
            && (int) ($metrics['ready_jobs'] ?? 0) === 0
            && (int) ($metrics['in_flight_jobs'] ?? 0) === 0) {
            return ['label' => 'Idle', 'color' => 'warning'];
        }

        if ($composeRunning === true) {
            return ['label' => 'Idle', 'color' => 'warning'];
        }

        return ['label' => 'Unknown', 'color' => 'gray'];
    }

    /**
     * @param  array<int, array<string, mixed>>  $services
     * @param  array{label:string,color:string,message:string}  $failedJobsSignal
     * @return array{label:string,color:string,message:string}
     */
    private function backgroundRefreshSignal(array $services, array $failedJobsSignal): array
    {
        if (collect($services)->contains(fn (array $service): bool => ($service['health']['label'] ?? null) === 'Down')) {
            return [
                'label' => 'Stopped',
                'color' => 'danger',
                'message' => 'One or more background refresh services appear down. Restart the affected service first.',
            ];
        }

        if (collect($services)->contains(fn (array $service): bool => ($service['health']['label'] ?? null) === 'Degraded')) {
            return [
                'label' => 'Degraded',
                'color' => 'warning',
                'message' => 'Background refresh is still running, but collection is degraded. A restart may help, but repeated failures need investigation.',
            ];
        }

        if (($failedJobsSignal['color'] ?? null) === 'danger') {
            return [
                'label' => 'Degraded',
                'color' => 'warning',
                'message' => 'Background refresh is still running, but recent failed jobs suggest degraded collection. Inspect the latest failure summary if this persists.',
            ];
        }

        if (collect($services)->contains(fn (array $service): bool => ($service['health']['label'] ?? null) === 'Unknown')) {
            return [
                'label' => 'Unknown',
                'color' => 'gray',
                'message' => 'Background refresh health cannot be determined from the currently available signals.',
            ];
        }

        return [
            'label' => 'Healthy',
            'color' => 'success',
            'message' => 'Queue heartbeats and recent failure signals currently look healthy.',
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $services
     * @param  array<string, mixed>  $metrics
     * @param  array{control_available:bool,error:?string,services:array<string, array<string, mixed>>}  $compose
     * @param  array{label:string,color:string,message:string}  $backgroundRefreshSignal
     * @return array<int, array{message:string,color:string}>
     */
    private function alerts(array $services, array $metrics, array $compose, array $backgroundRefreshSignal): array
    {
        $alerts = [];

        if (! $compose['control_available']) {
            $alerts[] = [
                'message' => 'One-click queue and scheduler controls require Docker Compose access from the app runtime. That access is unavailable right now, so the monitor falls back to heartbeats plus manual commands.',
                'color' => 'warning',
            ];
        }

        if (($metrics['ready_jobs'] ?? 0) > 0) {
            $alerts[] = [
                'message' => sprintf('There are %d ready queue job%s waiting to be processed.', (int) $metrics['ready_jobs'], (int) $metrics['ready_jobs'] === 1 ? '' : 's'),
                'color' => ((int) $metrics['ready_jobs']) > 50 ? 'danger' : 'warning',
            ];
        }

        if (($metrics['delayed_jobs'] ?? 0) > 0) {
            $alerts[] = [
                'message' => sprintf('There are %d delayed job%s scheduled for future execution.', (int) $metrics['delayed_jobs'], (int) $metrics['delayed_jobs'] === 1 ? '' : 's'),
                'color' => 'warning',
            ];
        }

        if (($metrics['failed_jobs'] ?? 0) > 0) {
            $alerts[] = [
                'message' => sprintf('There are %d failed jobs on record. %s', (int) $metrics['failed_jobs'], (string) (($metrics['failed_jobs_signal']['message'] ?? ''))),
                'color' => (string) (($metrics['failed_jobs_signal']['color'] ?? 'danger')),
            ];
        }

        if (($backgroundRefreshSignal['label'] ?? null) !== 'Healthy') {
            $alerts[] = [
                'message' => (string) $backgroundRefreshSignal['message'],
                'color' => (string) ($backgroundRefreshSignal['color'] ?? 'warning'),
            ];
        }

        foreach ($services as $service) {
            if (($service['health']['label'] ?? null) === 'Healthy') {
                continue;
            }

            $alerts[] = [
                'message' => sprintf('%s status is %s. %s', $service['label'], str($service['health']['label'])->lower()->value(), $service['heartbeat_freshness']),
                'color' => $service['health']['color'] ?? 'warning',
            ];
        }

        return $alerts;
    }

    private function composeServiceName(string $serviceKey): string
    {
        $config = config(sprintf('nodepilot.operations.services.%s', $serviceKey));

        if (! is_array($config) || ! isset($config['compose_service'])) {
            throw new RuntimeException(sprintf('Unknown managed application service [%s].', $serviceKey));
        }

        return (string) $config['compose_service'];
    }

    private function runComposeCommand(array $arguments): string
    {
        $projectDirectory = (string) config('nodepilot.operations.compose_working_dir', base_path());
        $composeFile = rtrim($projectDirectory, '/').'/compose.yaml';

        $process = new Process([
            'docker',
            'compose',
            '--project-directory',
            $projectDirectory,
            '--file',
            $composeFile,
            '--project-name',
            (string) config('nodepilot.operations.compose_project', 'nodepilot'),
            ...$arguments,
        ], base_path());
        $process->setTimeout(15);
        $process->run();

        if (! $process->isSuccessful()) {
            $error = trim($process->getErrorOutput()) !== ''
                ? trim($process->getErrorOutput())
                : trim($process->getOutput());

            throw new RuntimeException($error !== ''
                ? $error
                : 'Docker Compose is unavailable from the app runtime.');
        }

        return $process->getOutput();
    }
}
