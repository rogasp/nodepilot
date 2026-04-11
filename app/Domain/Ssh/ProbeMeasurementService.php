<?php

namespace App\Domain\Ssh;

use App\Models\ContainerSnapshot;
use App\Models\Server;
use App\Models\ServerAction;
use App\Models\User;
use Throwable;

class ProbeMeasurementService
{
    public function __construct(
        private readonly ReadOnlyServerStatusCollector $statusCollector,
        private readonly ReadOnlyDockerContainerSnapshotCollector $containerCollector,
        private readonly ReadOnlyDockerContainerLogsService $logService,
    ) {}

    /**
     * @return array{
     *     server: array{id:int, name:string, host:string, has_docker:bool},
     *     iterations:int,
     *     log_target:?string,
     *     probes:list<array{
     *         action_type:string,
     *         label:string,
     *         samples:list<array{iteration:int,status:string,measured_ms:float,wall_ms:float,audit_ms:?float,error:?string}>,
     *         summary:array{source:string,success_count:int,failure_count:int,min_ms:?float,median_ms:?float,p95_ms:?float,max_ms:?float,avg_ms:?float}
     *     }>,
     *     recommendations:list<string>
     * }
     */
    public function measure(Server $server, int $iterations = 5, bool $withLogs = false, ?User $user = null): array
    {
        if ($iterations < 1) {
            throw new \InvalidArgumentException('Iterations must be at least 1.');
        }

        $probes = [
            $this->measureProbe(
                $server,
                'server.refresh_status',
                'Read-only status probe',
                $iterations,
                fn (): ServerStatusData => $this->statusCollector->collect($server, $user),
            ),
        ];

        $logTarget = null;

        if ($server->has_docker) {
            $probes[] = $this->measureProbe(
                $server,
                'docker.refresh_container_snapshots',
                'Docker container inventory',
                $iterations,
                fn (): array => $this->containerCollector->collect($server, $user),
            );

            if ($withLogs) {
                $snapshot = $this->resolveLogSnapshot($server);

                if ($snapshot instanceof ContainerSnapshot) {
                    $logTarget = $snapshot->container_name;

                    $probes[] = $this->measureProbe(
                        $server,
                        'docker.container.view_logs',
                        sprintf('Bounded container logs (%s)', $snapshot->container_name),
                        $iterations,
                        fn (): string => $this->logService->view($server, $snapshot->id, $user),
                    );
                }
            }
        }

        return [
            'server' => [
                'id' => $server->id,
                'name' => $server->name,
                'host' => $server->host,
                'has_docker' => $server->has_docker,
            ],
            'iterations' => $iterations,
            'log_target' => $logTarget,
            'probes' => $probes,
            'recommendations' => $this->recommendations($probes),
        ];
    }

    protected function resolveLogSnapshot(Server $server): ?ContainerSnapshot
    {
        return $server->containerSnapshots()
            ->orderBy('container_name')
            ->first();
    }

    /**
     * @return array{
     *     action_type:string,
     *     label:string,
     *     samples:list<array{iteration:int,status:string,measured_ms:float,wall_ms:float,audit_ms:?float,error:?string}>,
     *     summary:array{source:string,success_count:int,failure_count:int,min_ms:?float,median_ms:?float,p95_ms:?float,max_ms:?float,avg_ms:?float}
     * }
     */
    protected function measureProbe(Server $server, string $actionType, string $label, int $iterations, callable $probe): array
    {
        $samples = [];

        for ($iteration = 1; $iteration <= $iterations; $iteration++) {
            $beforeActionId = $server->actions()
                ->where('action_type', $actionType)
                ->max('id');

            $wallStart = hrtime(true);
            $error = null;

            try {
                $probe();
            } catch (Throwable $throwable) {
                $error = $throwable->getMessage();
            }

            $wallMs = (hrtime(true) - $wallStart) / 1_000_000;

            $action = $server->actions()
                ->where('action_type', $actionType)
                ->when($beforeActionId !== null, fn ($query) => $query->where('id', '>', $beforeActionId))
                ->latest('id')
                ->first();

            $auditMs = $action instanceof ServerAction
                && $action->started_at !== null
                && $action->finished_at !== null
                ? (float) $action->started_at->diffInMilliseconds($action->finished_at)
                : null;

            $measuredMs = $auditMs ?? $wallMs;

            $samples[] = [
                'iteration' => $iteration,
                'status' => $action?->status ?? ($error === null ? 'unknown' : ServerAction::STATUS_FAILED),
                'measured_ms' => $measuredMs,
                'wall_ms' => $wallMs,
                'audit_ms' => $auditMs,
                'error' => $error ?? $action?->error_text,
            ];
        }

        return [
            'action_type' => $actionType,
            'label' => $label,
            'samples' => $samples,
            'summary' => $this->summarize($samples),
        ];
    }

    /**
     * @param  list<array{iteration:int,status:string,measured_ms:float,wall_ms:float,audit_ms:?float,error:?string}>  $samples
     * @return array{source:string,success_count:int,failure_count:int,min_ms:?float,median_ms:?float,p95_ms:?float,max_ms:?float,avg_ms:?float}
     */
    protected function summarize(array $samples): array
    {
        $successfulSamples = array_values(array_filter(
            $samples,
            static fn (array $sample): bool => $sample['status'] === ServerAction::STATUS_SUCCEEDED,
        ));

        $source = $this->shouldPreferWallClock($successfulSamples)
            ? 'wall'
            : 'audit';

        $successfulDurations = array_values(array_map(
            static fn (array $sample) => $source === 'wall' ? $sample['wall_ms'] : $sample['measured_ms'],
            $successfulSamples,
        ));

        sort($successfulDurations);

        return [
            'source' => $source,
            'success_count' => count($successfulDurations),
            'failure_count' => count($samples) - count($successfulDurations),
            'min_ms' => $successfulDurations !== [] ? $successfulDurations[0] : null,
            'median_ms' => $this->percentile($successfulDurations, 50),
            'p95_ms' => $this->percentile($successfulDurations, 95),
            'max_ms' => $successfulDurations !== [] ? $successfulDurations[array_key_last($successfulDurations)] : null,
            'avg_ms' => $successfulDurations !== [] ? array_sum($successfulDurations) / count($successfulDurations) : null,
        ];
    }

    /**
     * @param  list<array{iteration:int,status:string,measured_ms:float,wall_ms:float,audit_ms:?float,error:?string}>  $samples
     */
    protected function shouldPreferWallClock(array $samples): bool
    {
        if ($samples === []) {
            return false;
        }

        $allAuditDurationsPresent = collect($samples)->every(static fn (array $sample): bool => $sample['audit_ms'] !== null);

        if (! $allAuditDurationsPresent) {
            return false;
        }

        $allAuditDurationsAreRoundedSeconds = collect($samples)->every(
            static fn (array $sample): bool => fmod((float) $sample['audit_ms'], 1000.0) === 0.0,
        );

        $wallMedian = $this->percentile(array_values(array_map(
            static fn (array $sample): float => $sample['wall_ms'],
            $samples,
        )), 50);

        $meaningfulGapExists = collect($samples)->contains(
            static fn (array $sample): bool => abs(((float) $sample['audit_ms']) - $sample['wall_ms']) >= 100.0,
        );

        return $allAuditDurationsAreRoundedSeconds
            && $wallMedian !== null
            && $wallMedian >= 100.0
            && $meaningfulGapExists;
    }

    /**
     * @param  list<float>  $values
     */
    protected function percentile(array $values, int $percentile): ?float
    {
        if ($values === []) {
            return null;
        }

        $index = (int) ceil((count($values) * $percentile) / 100) - 1;

        return $values[max(0, min(count($values) - 1, $index))];
    }

    /**
     * @param  list<array{
     *     action_type:string,
     *     label:string,
     *     samples:list<array{iteration:int,status:string,measured_ms:float,wall_ms:float,audit_ms:?float,error:?string}>,
     *     summary:array{source:string,success_count:int,failure_count:int,min_ms:?float,median_ms:?float,p95_ms:?float,max_ms:?float,avg_ms:?float}
     * }>  $probes
     * @return list<string>
     */
    protected function recommendations(array $probes): array
    {
        $recommendations = [];

        /** @var array{summary:array{median_ms:?float,p95_ms:?float}}|null $statusProbe */
        $statusProbe = collect($probes)->firstWhere('action_type', 'server.refresh_status');
        /** @var array{summary:array{median_ms:?float,p95_ms:?float}}|null $containerProbe */
        $containerProbe = collect($probes)->firstWhere('action_type', 'docker.refresh_container_snapshots');

        if ($statusProbe !== null && $statusProbe['summary']['p95_ms'] !== null) {
            $statusP95 = $statusProbe['summary']['p95_ms'];

            if ($statusP95 <= 1500) {
                $recommendations[] = 'The base status probe is light enough to trial a 1-5 minute cadence on a small fleet.';
            } elseif ($statusP95 <= 5000) {
                $recommendations[] = 'The base status probe is moderate in cost; start with a 5 minute cadence and tighten only after watching queue behavior.';
            } else {
                $recommendations[] = 'The base status probe is relatively heavy; avoid high-frequency polling until the transport or probe scope is split further.';
            }
        }

        if (collect($probes)->contains(fn (array $probe): bool => $probe['summary']['source'] === 'wall')) {
            $recommendations[] = 'Audit timestamps were rounded to whole seconds during this run, so wall-clock timings were used for cadence guidance.';
        }

        if ($statusProbe !== null && $containerProbe !== null
            && $statusProbe['summary']['median_ms'] !== null
            && $containerProbe['summary']['median_ms'] !== null) {
            $statusMedian = $statusProbe['summary']['median_ms'];
            $containerMedian = $containerProbe['summary']['median_ms'];

            if ($containerMedian >= ($statusMedian * 2)) {
                $recommendations[] = 'Docker inventory is materially slower than the base status probe, so it should run on a slower cadence than runtime status.';
            } else {
                $recommendations[] = 'Docker inventory is close enough to the base status probe that a shared cadence may be acceptable for a small fleet.';
            }
        }

        if (collect($probes)->contains(fn (array $probe): bool => $probe['action_type'] === 'docker.container.view_logs')) {
            $recommendations[] = 'Container log reads should remain on-demand only; they are useful for comparison but not a background polling target.';
        }

        $recommendations[] = 'Kernel, OS release, Docker version, and Docker Compose version should move into a slower inventory profile even if base runtime status is refreshed more frequently.';

        return $recommendations;
    }
}
