<?php

namespace App\Domain\Ssh;

use App\Domain\Ssh\Exceptions\ServerStatusCollectionException;

class ReadOnlyRuntimeTelemetryParser
{
    public function parse(string $output): RuntimeTelemetryData
    {
        $sections = $this->splitSections($output);

        [$uptimeSeconds] = $this->parseUptime($this->requireSection($sections, 'uptime'));
        [$cpuLoad1, $cpuLoad5, $cpuLoad15] = $this->parseLoadAverage($this->requireSection($sections, 'loadavg'));
        [$memoryTotalMb, $memoryUsedMb] = $this->parseMemory($this->requireSection($sections, 'memory'));
        [$diskTotalKb, $diskUsedKb, $filesystem, $mountPoint] = $this->parseDisk($this->requireSection($sections, 'disk'));

        return new RuntimeTelemetryData(
            uptimeSeconds: $uptimeSeconds,
            cpuLoad1: $cpuLoad1,
            cpuLoad5: $cpuLoad5,
            cpuLoad15: $cpuLoad15,
            memoryTotalMb: $memoryTotalMb,
            memoryUsedMb: $memoryUsedMb,
            diskTotalKb: $diskTotalKb,
            diskUsedKb: $diskUsedKb,
            filesystem: $filesystem,
            mountPoint: $mountPoint,
        );
    }

    /**
     * @return array<string, string>
     */
    protected function splitSections(string $output): array
    {
        $lines = preg_split('/\r?\n/', trim($output)) ?: [];
        $sections = [];
        $currentSection = null;

        foreach ($lines as $line) {
            if (str_starts_with($line, '__NODEPILOT_SECTION__:')) {
                $currentSection = substr($line, strlen('__NODEPILOT_SECTION__:'));
                $sections[$currentSection] = '';

                continue;
            }

            if ($currentSection === null) {
                continue;
            }

            $sections[$currentSection] .= ($sections[$currentSection] === '' ? '' : "\n").$line;
        }

        return $sections;
    }

    /**
     * @param  array<string, string>  $sections
     */
    protected function requireSection(array $sections, string $key): string
    {
        $section = $sections[$key] ?? null;

        if (! is_string($section) || trim($section) === '') {
            throw new ServerStatusCollectionException(sprintf('The runtime telemetry probe did not return the required [%s] section.', $key));
        }

        return $section;
    }

    /**
     * @return array{0:int}
     */
    protected function parseUptime(string $section): array
    {
        $parts = preg_split('/\s+/', trim($section)) ?: [];
        $uptime = $parts[0] ?? null;

        if (! is_string($uptime) || ! is_numeric($uptime)) {
            throw new ServerStatusCollectionException('The runtime telemetry probe returned an invalid uptime payload.');
        }

        return [(int) floor((float) $uptime)];
    }

    /**
     * @return array{0:float, 1:float, 2:float}
     */
    protected function parseLoadAverage(string $section): array
    {
        $parts = preg_split('/\s+/', trim($section)) ?: [];

        if (count($parts) < 3 || ! is_numeric($parts[0]) || ! is_numeric($parts[1]) || ! is_numeric($parts[2])) {
            throw new ServerStatusCollectionException('The runtime telemetry probe returned an invalid load average payload.');
        }

        return [(float) $parts[0], (float) $parts[1], (float) $parts[2]];
    }

    /**
     * @return array{0:int, 1:int}
     */
    protected function parseMemory(string $section): array
    {
        $lines = preg_split('/\r?\n/', trim($section)) ?: [];

        foreach ($lines as $line) {
            $normalizedLine = preg_replace('/\s+/', ' ', trim($line));

            if (! is_string($normalizedLine) || ! str_starts_with($normalizedLine, 'Mem: ')) {
                continue;
            }

            $parts = explode(' ', $normalizedLine);

            if (count($parts) < 3 || ! is_numeric($parts[1]) || ! is_numeric($parts[2])) {
                break;
            }

            return [(int) $parts[1], (int) $parts[2]];
        }

        throw new ServerStatusCollectionException('The runtime telemetry probe returned an invalid memory payload.');
    }

    /**
     * @return array{0:int, 1:int, 2:string, 3:string}
     */
    protected function parseDisk(string $section): array
    {
        $lines = preg_split('/\r?\n/', trim($section)) ?: [];

        if (count($lines) < 2) {
            throw new ServerStatusCollectionException('The runtime telemetry probe returned an invalid disk payload.');
        }

        $line = preg_replace('/\s+/', ' ', trim($lines[1]));

        if (! is_string($line)) {
            throw new ServerStatusCollectionException('The runtime telemetry probe returned an invalid disk payload.');
        }

        $parts = explode(' ', $line);

        if (count($parts) < 6 || ! is_numeric($parts[1]) || ! is_numeric($parts[2])) {
            throw new ServerStatusCollectionException('The runtime telemetry probe returned an invalid disk payload.');
        }

        return [(int) $parts[1], (int) $parts[2], $parts[0], $parts[5]];
    }
}
