<?php

namespace App\Http\Controllers;

use App\Domain\Ssh\RuntimeTelemetryData;
use App\Domain\Telemetry\IngestRuntimeTelemetryService;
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
            );
        } catch (RuntimeTelemetryIngestException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 409);
        }

        return response()->json([
            'status' => 'accepted',
            'collected_at' => $snapshot->collected_at?->toIso8601String(),
        ], 202);
    }
}