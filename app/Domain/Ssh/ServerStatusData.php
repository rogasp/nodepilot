<?php

namespace App\Domain\Ssh;

final readonly class ServerStatusData
{
    public function __construct(
        public string $osName,
        public ?string $osVersion,
        public string $kernelVersion,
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
        public ?string $dockerVersion = null,
        public ?string $dockerComposeVersion = null,
    ) {}

    /**
     * @return array<string, int|float|string|null>
     */
    public function toArray(): array
    {
        return [
            'os_name' => $this->osName,
            'os_version' => $this->osVersion,
            'kernel_version' => $this->kernelVersion,
            'uptime_seconds' => $this->uptimeSeconds,
            'cpu_load_1' => $this->cpuLoad1,
            'cpu_load_5' => $this->cpuLoad5,
            'cpu_load_15' => $this->cpuLoad15,
            'memory_total_mb' => $this->memoryTotalMb,
            'memory_used_mb' => $this->memoryUsedMb,
            'disk_total_kb' => $this->diskTotalKb,
            'disk_used_kb' => $this->diskUsedKb,
            'filesystem' => $this->filesystem,
            'mount_point' => $this->mountPoint,
            'docker_version' => $this->dockerVersion,
            'docker_compose_version' => $this->dockerComposeVersion,
        ];
    }
}
