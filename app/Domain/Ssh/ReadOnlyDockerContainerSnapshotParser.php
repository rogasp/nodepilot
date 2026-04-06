<?php

namespace App\Domain\Ssh;

use App\Domain\Ssh\Exceptions\DockerContainerSnapshotCollectionException;
use JsonException;

class ReadOnlyDockerContainerSnapshotParser
{
    /**
     * @return list<DockerContainerSnapshotData>
     */
    public function parse(string $output): array
    {
        $lines = preg_split('/\r?\n/', trim($output)) ?: [];
        $snapshots = [];

        foreach ($lines as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            try {
                /** @var array<string, mixed> $payload */
                $payload = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new DockerContainerSnapshotCollectionException('The Docker container inventory probe returned invalid JSON.');
            }

            $snapshots[] = new DockerContainerSnapshotData(
                containerName: $this->requireString($payload, 'Names'),
                containerId: $this->requireString($payload, 'ID'),
                image: $this->requireString($payload, 'Image'),
                state: $this->requireString($payload, 'State'),
                statusText: $this->requireString($payload, 'Status'),
                ports: $this->parsePorts($payload['Ports'] ?? ''),
            );
        }

        return $snapshots;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function requireString(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;

        if (! is_string($value) || trim($value) === '') {
            throw new DockerContainerSnapshotCollectionException(sprintf('The Docker container inventory probe did not return a usable [%s] field.', $key));
        }

        return trim($value);
    }

    /**
     * @return list<string>
     */
    protected function parsePorts(mixed $value): array
    {
        if (! is_string($value) || trim($value) === '') {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (string $port): string => trim($port),
            explode(',', $value),
        ), static fn (string $port): bool => $port !== ''));
    }
}
