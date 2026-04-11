<?php

namespace App\Domain\Ssh;

use App\Models\Server;
use App\Models\ServerStatus;

class RuntimeTelemetrySnapshotStore
{
    public function store(Server $server, ServerStatus $baseline, RuntimeTelemetryData $telemetry): ServerStatus
    {
        return $server->statuses()->create([
            'os_name' => $baseline->os_name,
            'os_version' => $baseline->os_version,
            'kernel_version' => $baseline->kernel_version,
            'uptime_seconds' => $telemetry->uptimeSeconds,
            'cpu_load_1' => $telemetry->cpuLoad1,
            'cpu_load_5' => $telemetry->cpuLoad5,
            'cpu_load_15' => $telemetry->cpuLoad15,
            'memory_total_mb' => $telemetry->memoryTotalMb,
            'memory_used_mb' => $telemetry->memoryUsedMb,
            'disk_total_kb' => $telemetry->diskTotalKb,
            'disk_used_kb' => $telemetry->diskUsedKb,
            'filesystem' => $telemetry->filesystem,
            'mount_point' => $telemetry->mountPoint,
            'docker_version' => $baseline->docker_version,
            'docker_compose_version' => $baseline->docker_compose_version,
            'collected_at' => now(),
        ]);
    }
}
