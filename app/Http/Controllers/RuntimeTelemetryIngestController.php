<?php

namespace App\Http\Controllers;

use App\Domain\Ssh\RuntimeTelemetryData;
use App\Domain\Telemetry\IngestRuntimeTelemetryService;
use App\Domain\Telemetry\PushTelemetryLifecycleManager;
use App\Domain\Telemetry\PushTelemetrySettingsManager;
use App\Domain\Telemetry\RuntimeTelemetryIngestException;
use App\Http\Requests\StoreRuntimeTelemetryRequest;
use App\Models\Server;
use Illuminate\Http\JsonResponse;

class RuntimeTelemetryIngestController extends Controller
{
    public function __invoke(
        StoreRuntimeTelemetryRequest $request,
        Server $server,
        IngestRuntimeTelemetryService $ingestRuntimeTelemetry,
        PushTelemetryLifecycleManager $lifecycle,
        PushTelemetrySettingsManager $settings,
    ): JsonResponse {
        if ($server->runtime_telemetry_transport !== 'push') {
            return response()->json([
                'message' => 'Push runtime telemetry is not enabled for this server.',
            ], 409);
        }

        if (! $server->matchesRuntimeTelemetryToken($request->bearerToken())) {
            return response()->json([
                'message' => 'Invalid runtime telemetry token.',
            ], 401);
        }

        $server = $lifecycle->resumeIfPauseExpired($server);
        $settingsPayload = $settings->payload($server);

        if (! $lifecycle->canAccept($server)) {
            return response()->json(array_merge($lifecycle->blockedResponsePayload($server), $settingsPayload), 409);
        }

        try {
            $snapshot = $ingestRuntimeTelemetry->ingest(
                $server,
                new RuntimeTelemetryData(
                    uptimeSeconds: (int) $request->integer('uptime_seconds'),
                    cpuLoad1: (float) $request->input('cpu_load_1'),
                    cpuLoad5: (float) $request->input('cpu_load_5'),
                    cpuLoad15: (float) $request->input('cpu_load_15'),
                    memoryTotalMb: (int) $request->integer('memory_total_mb'),
                    memoryUsedMb: (int) $request->integer('memory_used_mb'),
                    diskTotalKb: (int) $request->integer('disk_total_kb'),
                    diskUsedKb: (int) $request->integer('disk_used_kb'),
                    filesystem: (string) $request->string('filesystem'),
                    mountPoint: (string) $request->string('mount_point'),
                ),
                diagnostics: $request->safe()->only([
                    'agent_version',
                    'settings_revision',
                    'collection_duration_ms',
                    'collection_complete',
                    'collection_errors',
                    'agent_control_state',
                    'agent_previously_paused',
                ]),
            );

            $server = $lifecycle->recordSuccess($server->fresh(), $snapshot->collected_at);
        } catch (RuntimeTelemetryIngestException $exception) {
            $server = $lifecycle->recordFailure($server->fresh(), $exception);

            return response()->json([
                'message' => $exception->getMessage(),
                'control_state' => $lifecycle->state($server),
                'retry_after_seconds' => $lifecycle->retryAfterSeconds($server),
                'reason' => $server->push_reporting_last_error,
            ] + $settingsPayload, 409);
        }

        return response()->json([
            'status' => 'accepted',
            'collected_at' => $snapshot->collected_at?->toIso8601String(),
            'control_state' => $lifecycle->state($server),
        ] + $settingsPayload, 202);
    }
}
