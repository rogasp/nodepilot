<?php

namespace App\Domain\Ssh;

final readonly class RuntimeTelemetryData
{
    public function __construct(
        public int $uptimeSeconds,
        public float $cpuLoad1,
        public float $cpuLoad5,
        public float $cpuLoad15,
        public int $memoryTotalMb,
        public int $memoryUsedMb,
        public int $diskTotalKb,
        public int $diskUsedKb,
        public string $filesystem,
        public string $mountPoint,
    ) {}

    public static function fromServerStatusData(ServerStatusData $statusData): self
    {
        return new self(
            uptimeSeconds: $statusData->uptimeSeconds,
            cpuLoad1: $statusData->cpuLoad1,
            cpuLoad5: $statusData->cpuLoad5,
            cpuLoad15: $statusData->cpuLoad15,
            memoryTotalMb: $statusData->memoryTotalMb,
            memoryUsedMb: $statusData->memoryUsedMb,
            diskTotalKb: $statusData->diskTotalKb,
            diskUsedKb: $statusData->diskUsedKb,
            filesystem: $statusData->filesystem,
            mountPoint: $statusData->mountPoint,
        );
    }
}
