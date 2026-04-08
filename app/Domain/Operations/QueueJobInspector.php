<?php

namespace App\Domain\Operations;

use Carbon\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class QueueJobInspector
{
    /**
     * @param  object  $jobRow
     * @return array<string, mixed>
     */
    public function inspectQueuedJob(object $jobRow, string $status): array
    {
        $payload = $this->decodePayload($jobRow->payload ?? null);
        $jobClass = $this->jobClassFromPayload($payload);
        $serverReference = $this->extractServerReference($payload);

        return [
            'id' => (int) ($jobRow->id ?? 0),
            'status' => $status,
            'queue' => (string) ($jobRow->queue ?? 'default'),
            'attempts' => (int) ($jobRow->attempts ?? 0),
            'job_class' => $jobClass,
            'job_label' => $this->jobLabel($jobClass),
            'server' => $serverReference,
            'created_at' => $this->formatUnixTimestamp($jobRow->created_at ?? null),
            'available_at' => $this->formatUnixTimestamp($jobRow->available_at ?? null),
            'reserved_at' => $this->formatUnixTimestamp($jobRow->reserved_at ?? null),
            'payload' => $this->prettyPayload($payload),
        ];
    }

    /**
     * @param  object  $jobRow
     * @return array<string, mixed>
     */
    public function inspectFailedJob(object $jobRow): array
    {
        $payload = $this->decodePayload($jobRow->payload ?? null);
        $jobClass = $this->jobClassFromPayload($payload);
        $serverReference = $this->extractServerReference($payload);

        return [
            'id' => (int) ($jobRow->id ?? 0),
            'uuid' => (string) ($jobRow->uuid ?? ''),
            'queue' => (string) ($jobRow->queue ?? 'default'),
            'job_class' => $jobClass,
            'job_label' => $this->jobLabel($jobClass),
            'server' => $serverReference,
            'failed_at' => $this->formatDateTime($jobRow->failed_at ?? null),
            'summary' => $this->summarizeException($jobRow->exception ?? null),
            'exception' => is_string($jobRow->exception ?? null) ? trim((string) $jobRow->exception) : null,
            'payload' => $this->prettyPayload($payload),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decodePayload(mixed $payload): array
    {
        if (! is_string($payload) || trim($payload) === '') {
            return [];
        }

        $decoded = json_decode($payload, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function jobClassFromPayload(array $payload): ?string
    {
        $jobClass = Arr::get($payload, 'displayName')
            ?? Arr::get($payload, 'data.commandName');

        return is_string($jobClass) && $jobClass !== '' ? $jobClass : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function extractServerReference(array $payload): ?array
    {
        $command = Arr::get($payload, 'data.command');

        if (! is_string($command) || $command === '') {
            return null;
        }

        if (! preg_match('/s:\d+:"class";s:\d+:"App\\\\Models\\\\Server";s:\d+:"id";(i:(\d+)|s:\d+:"(\d+)")/', $command, $matches)) {
            return null;
        }

        $serverId = isset($matches[2]) && $matches[2] !== ''
            ? (int) $matches[2]
            : (int) ($matches[3] ?? 0);

        if ($serverId <= 0) {
            return null;
        }

        $server = DB::table('servers')
            ->select(['id', 'name', 'host'])
            ->where('id', $serverId)
            ->first();

        if ($server === null) {
            return ['id' => $serverId, 'name' => null, 'host' => null];
        }

        return [
            'id' => (int) $server->id,
            'name' => $server->name !== null ? (string) $server->name : null,
            'host' => $server->host !== null ? (string) $server->host : null,
        ];
    }

    private function jobLabel(?string $jobClass): string
    {
        if ($jobClass === null) {
            return 'Unknown Job';
        }

        return (string) str(class_basename($jobClass))
            ->beforeLast('Job')
            ->headline();
    }

    private function formatUnixTimestamp(mixed $timestamp): ?string
    {
        if (! is_numeric($timestamp)) {
            return null;
        }

        return Carbon::createFromTimestamp((int) $timestamp)
            ->timezone((string) config('app.timezone', 'UTC'))
            ->format('Y-m-d H:i:s');
    }

    private function formatDateTime(mixed $dateTime): ?string
    {
        if ($dateTime === null) {
            return null;
        }

        return Carbon::parse($dateTime)
            ->timezone((string) config('app.timezone', 'UTC'))
            ->format('Y-m-d H:i:s');
    }

    private function summarizeException(mixed $exception): ?string
    {
        if (! is_string($exception) || trim($exception) === '') {
            return null;
        }

        return (string) str($exception)
            ->squish()
            ->limit(220)
            ->value();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function prettyPayload(array $payload): ?string
    {
        if ($payload === []) {
            return null;
        }

        $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        return is_string($encoded) ? $encoded : null;
    }
}