<?php

namespace App\Domain\Telemetry;

use App\Models\Server;
use Illuminate\Support\Carbon;
use Throwable;

class PushTelemetryLifecycleManager
{
    public const STATE_ACTIVE = 'active';

    public const STATE_PAUSED = 'paused';

    public const STATE_STOPPED = 'stopped';

    private const PAUSE_AFTER_FAILURES = 2;

    private const STOP_AFTER_FAILURES = 4;

    private const PAUSE_MINUTES = 30;

    private const PAUSED_POLL_SECONDS = 300;

    private const STOPPED_POLL_SECONDS = 900;

    public function canAccept(Server $server): bool
    {
        $server = $this->resumeIfPauseExpired($server);

        return ! in_array($this->state($server), [self::STATE_PAUSED, self::STATE_STOPPED], true);
    }

    public function resumeIfPauseExpired(Server $server): Server
    {
        if ($this->state($server) !== self::STATE_PAUSED) {
            return $server;
        }

        $pausedUntil = $server->push_reporting_paused_until;

        if (! $pausedUntil instanceof Carbon || $pausedUntil->isFuture()) {
            return $server;
        }

        return $this->update($server, [
            'push_reporting_state' => self::STATE_ACTIVE,
            'push_reporting_paused_until' => null,
        ]);
    }

    public function recordSuccess(Server $server, ?Carbon $reportedAt = null): Server
    {
        return $this->update($server, [
            'push_reporting_state' => self::STATE_ACTIVE,
            'push_reporting_failures' => 0,
            'push_reporting_paused_until' => null,
            'push_reporting_last_failure_at' => null,
            'push_reporting_last_error' => null,
            'push_reporting_last_reported_at' => $reportedAt ?? now(),
        ]);
    }

    public function recordFailure(Server $server, Throwable|string $error): Server
    {
        $failures = max(0, (int) $server->push_reporting_failures) + 1;
        $state = self::STATE_ACTIVE;
        $pausedUntil = null;

        if ($failures >= self::STOP_AFTER_FAILURES) {
            $state = self::STATE_STOPPED;
        } elseif ($failures >= self::PAUSE_AFTER_FAILURES) {
            $state = self::STATE_PAUSED;
            $pausedUntil = now()->addMinutes(self::PAUSE_MINUTES);
        }

        return $this->update($server, [
            'push_reporting_state' => $state,
            'push_reporting_failures' => $failures,
            'push_reporting_paused_until' => $pausedUntil,
            'push_reporting_last_failure_at' => now(),
            'push_reporting_last_error' => $this->normalizeError($error),
        ]);
    }

    public function reset(Server $server): Server
    {
        return $this->update($server, [
            'push_reporting_state' => self::STATE_ACTIVE,
            'push_reporting_failures' => 0,
            'push_reporting_paused_until' => null,
            'push_reporting_last_failure_at' => null,
            'push_reporting_last_error' => null,
        ]);
    }

    /**
     * @return array{label:string,reason:?string,failures:int,retry_after_seconds:int,paused_until:?string,last_reported_at:?string}
     */
    public function presentation(Server $server): array
    {
        $server = $this->resumeIfPauseExpired($server);
        $state = $this->state($server);
        $reason = $server->push_reporting_last_error;

        if ($state === self::STATE_PAUSED) {
            $pausedUntil = $server->push_reporting_paused_until;

            return [
                'label' => $pausedUntil instanceof Carbon
                    ? sprintf('Paused until %s', $pausedUntil->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s T'))
                    : 'Paused',
                'reason' => is_string($reason) && $reason !== '' ? $reason : 'Push reporting is paused after repeated ingest failures.',
                'failures' => (int) $server->push_reporting_failures,
                'retry_after_seconds' => $this->retryAfterSeconds($server),
                'paused_until' => $pausedUntil?->toIso8601String(),
                'last_reported_at' => $server->push_reporting_last_reported_at?->toIso8601String(),
            ];
        }

        if ($state === self::STATE_STOPPED) {
            return [
                'label' => 'Stopped',
                'reason' => is_string($reason) && $reason !== '' ? $reason : 'Push reporting was stopped after repeated failures. Reset the push lifecycle after investigating the agent or Nodepilot ingress path.',
                'failures' => (int) $server->push_reporting_failures,
                'retry_after_seconds' => $this->retryAfterSeconds($server),
                'paused_until' => null,
                'last_reported_at' => $server->push_reporting_last_reported_at?->toIso8601String(),
            ];
        }

        return [
            'label' => (int) $server->push_reporting_failures > 0 ? 'Active with retry history' : 'Active',
            'reason' => (int) $server->push_reporting_failures > 0 && is_string($reason) && $reason !== '' ? $reason : null,
            'failures' => (int) $server->push_reporting_failures,
            'retry_after_seconds' => 0,
            'paused_until' => null,
            'last_reported_at' => $server->push_reporting_last_reported_at?->toIso8601String(),
        ];
    }

    /**
     * @return array{message:string,control_state:string,retry_after_seconds:int,paused_until:?string,reason:?string}
     */
    public function blockedResponsePayload(Server $server): array
    {
        $presentation = $this->presentation($server);
        $state = $this->state($server);

        return [
            'message' => $state === self::STATE_STOPPED
                ? 'Push reporting is stopped for this server until an operator resets it.'
                : 'Push reporting is temporarily paused for this server.',
            'control_state' => $state,
            'retry_after_seconds' => $presentation['retry_after_seconds'],
            'paused_until' => $presentation['paused_until'],
            'reason' => $presentation['reason'],
        ];
    }

    public function state(Server $server): string
    {
        $value = $server->push_reporting_state;

        return in_array($value, [self::STATE_ACTIVE, self::STATE_PAUSED, self::STATE_STOPPED], true)
            ? $value
            : self::STATE_ACTIVE;
    }

    public function retryAfterSeconds(Server $server): int
    {
        return match ($this->state($server)) {
            self::STATE_PAUSED => max(1, now()->diffInSeconds($server->push_reporting_paused_until ?? now(), false)),
            self::STATE_STOPPED => self::STOPPED_POLL_SECONDS,
            default => 0,
        };
    }

    /**
     * @param  array<string, mixed>  $updates
     */
    private function update(Server $server, array $updates): Server
    {
        $server->forceFill($updates)->save();

        return $server->refresh();
    }

    private function normalizeError(Throwable|string $error): string
    {
        $message = $error instanceof Throwable ? $error->getMessage() : $error;
        $message = trim($message);

        if ($message === '' && $error instanceof Throwable) {
            $message = $error::class;
        }

        return mb_substr($message, 0, 500);
    }
}
