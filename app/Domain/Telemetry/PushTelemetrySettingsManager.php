<?php

namespace App\Domain\Telemetry;

use App\Models\Server;

class PushTelemetrySettingsManager
{
    public const DEFAULT_INTERVAL_SECONDS = 60;

    public const DEFAULT_TIMEOUT_SECONDS = 5;

    public const DEFAULT_MAX_BACKOFF_SECONDS = 900;

    public const DEFAULT_PAUSED_POLL_SECONDS = 300;

    /**
     * @return array{interval_seconds:int,timeout_seconds:int,max_backoff_seconds:int,paused_poll_seconds:int}
     */
    public function settings(Server $server): array
    {
        return [
            'interval_seconds' => max(5, (int) ($server->push_agent_interval_seconds ?? self::DEFAULT_INTERVAL_SECONDS)),
            'timeout_seconds' => max(1, (int) ($server->push_agent_timeout_seconds ?? self::DEFAULT_TIMEOUT_SECONDS)),
            'max_backoff_seconds' => max(30, (int) ($server->push_agent_max_backoff_seconds ?? self::DEFAULT_MAX_BACKOFF_SECONDS)),
            'paused_poll_seconds' => max(30, (int) ($server->push_agent_paused_poll_seconds ?? self::DEFAULT_PAUSED_POLL_SECONDS)),
        ];
    }

    public function revision(Server $server): string
    {
        return sha1(json_encode($this->settings($server), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]');
    }

    /**
     * @return array{settings_revision:string,settings:array{interval_seconds:int,timeout_seconds:int,max_backoff_seconds:int,paused_poll_seconds:int}}
     */
    public function payload(Server $server): array
    {
        return [
            'settings_revision' => $this->revision($server),
            'settings' => $this->settings($server),
        ];
    }

    /**
     * @param  array<string, mixed>  $diagnostics
     */
    public function recordDiagnostics(Server $server, array $diagnostics): Server
    {
        $server->forceFill([
            'push_agent_version' => $this->stringOrNull($diagnostics['agent_version'] ?? null),
            'push_agent_last_reported_settings_revision' => $this->stringOrNull($diagnostics['settings_revision'] ?? null),
            'push_agent_last_collection_duration_ms' => $this->intOrNull($diagnostics['collection_duration_ms'] ?? null),
            'push_agent_last_collection_complete' => array_key_exists('collection_complete', $diagnostics)
                ? (bool) $diagnostics['collection_complete']
                : $server->push_agent_last_collection_complete,
            'push_agent_last_collection_errors_json' => $this->arrayOrNull($diagnostics['collection_errors'] ?? null),
            'push_agent_last_reported_state' => $this->stringOrNull($diagnostics['agent_control_state'] ?? null),
            'push_agent_last_reported_paused' => array_key_exists('agent_previously_paused', $diagnostics)
                ? (bool) $diagnostics['agent_previously_paused']
                : $server->push_agent_last_reported_paused,
            'push_agent_last_sync_at' => now(),
        ])->save();

        return $server->refresh();
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, 255) : null;
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * @return list<string>|null
     */
    private function arrayOrNull(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        return collect($value)
            ->filter(fn (mixed $entry): bool => is_string($entry) && trim($entry) !== '')
            ->map(fn (string $entry): string => mb_substr(trim($entry), 0, 500))
            ->values()
            ->all();
    }
}
