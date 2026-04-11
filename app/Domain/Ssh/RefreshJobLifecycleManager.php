<?php

namespace App\Domain\Ssh;

use App\Models\Server;
use Illuminate\Support\Carbon;
use Throwable;

class RefreshJobLifecycleManager
{
    public const SUBSYSTEM_STATUS = 'status';

    public const SUBSYSTEM_RUNTIME = 'runtime';

    public const STATE_ACTIVE = 'active';

    public const STATE_PAUSED = 'paused';

    public const STATE_STOPPED = 'stopped';

    private const PAUSE_AFTER_FAILURES = 2;

    private const STOP_AFTER_FAILURES = 4;

    private const PAUSE_MINUTES = 30;

    public function canDispatch(Server $server, string $subsystem): bool
    {
        $server = $this->resumeIfPauseExpired($server, $subsystem);

        return ! in_array($this->state($server, $subsystem), [self::STATE_PAUSED, self::STATE_STOPPED], true);
    }

    public function resumeIfPauseExpired(Server $server, string $subsystem): Server
    {
        if ($this->state($server, $subsystem) !== self::STATE_PAUSED) {
            return $server;
        }

        $pausedUntil = $this->pausedUntil($server, $subsystem);

        if (! $pausedUntil instanceof Carbon || $pausedUntil->isFuture()) {
            return $server;
        }

        return $this->update($server, [
            $this->column($subsystem, 'state') => self::STATE_ACTIVE,
            $this->column($subsystem, 'paused_until') => null,
        ]);
    }

    public function recordSuccess(Server $server, string $subsystem): Server
    {
        return $this->update($server, [
            $this->column($subsystem, 'state') => self::STATE_ACTIVE,
            $this->column($subsystem, 'failures') => 0,
            $this->column($subsystem, 'paused_until') => null,
            $this->column($subsystem, 'last_failure_at') => null,
            $this->column($subsystem, 'last_error') => null,
        ]);
    }

    public function recordFailure(Server $server, string $subsystem, Throwable $exception): Server
    {
        $failures = $this->failures($server, $subsystem) + 1;
        $state = self::STATE_ACTIVE;
        $pausedUntil = null;

        if ($failures >= self::STOP_AFTER_FAILURES) {
            $state = self::STATE_STOPPED;
        } elseif ($failures >= self::PAUSE_AFTER_FAILURES) {
            $state = self::STATE_PAUSED;
            $pausedUntil = now()->addMinutes(self::PAUSE_MINUTES);
        }

        return $this->update($server, [
            $this->column($subsystem, 'state') => $state,
            $this->column($subsystem, 'failures') => $failures,
            $this->column($subsystem, 'paused_until') => $pausedUntil,
            $this->column($subsystem, 'last_failure_at') => now(),
            $this->column($subsystem, 'last_error') => $this->normalizeError($exception),
        ]);
    }

    public function reset(Server $server, ?string $subsystem = null): Server
    {
        $updates = [];

        foreach ($subsystem !== null ? [$subsystem] : [self::SUBSYSTEM_STATUS, self::SUBSYSTEM_RUNTIME] as $entry) {
            $updates[$this->column($entry, 'state')] = self::STATE_ACTIVE;
            $updates[$this->column($entry, 'failures')] = 0;
            $updates[$this->column($entry, 'paused_until')] = null;
            $updates[$this->column($entry, 'last_failure_at')] = null;
            $updates[$this->column($entry, 'last_error')] = null;
        }

        return $this->update($server, $updates);
    }

    /**
     * @return array{label:string,reason:?string,failures:int}
     */
    public function presentation(Server $server, string $subsystem): array
    {
        $state = $this->state($server, $subsystem);
        $failures = $this->failures($server, $subsystem);
        $reason = $server->{$this->column($subsystem, 'last_error')};

        if ($state === self::STATE_PAUSED) {
            $pausedUntil = $this->pausedUntil($server, $subsystem);

            return [
                'label' => $pausedUntil instanceof Carbon
                    ? sprintf('Paused until %s', $pausedUntil->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s T'))
                    : 'Paused',
                'reason' => is_string($reason) && $reason !== '' ? $reason : 'Automatic retries are paused after repeated SSH refresh failures.',
                'failures' => $failures,
            ];
        }

        if ($state === self::STATE_STOPPED) {
            return [
                'label' => 'Stopped',
                'reason' => is_string($reason) && $reason !== '' ? $reason : 'Recurring SSH refreshes were stopped after repeated failures. Reset the refresh lifecycle after fixing the server.',
                'failures' => $failures,
            ];
        }

        return [
            'label' => $failures > 0 ? 'Active with retry history' : 'Active',
            'reason' => $failures > 0 && is_string($reason) && $reason !== '' ? $reason : null,
            'failures' => $failures,
        ];
    }

    public function state(Server $server, string $subsystem): string
    {
        $value = $server->{$this->column($subsystem, 'state')};

        return in_array($value, [self::STATE_ACTIVE, self::STATE_PAUSED, self::STATE_STOPPED], true)
            ? $value
            : self::STATE_ACTIVE;
    }

    public function failures(Server $server, string $subsystem): int
    {
        return max(0, (int) ($server->{$this->column($subsystem, 'failures')} ?? 0));
    }

    private function pausedUntil(Server $server, string $subsystem): ?Carbon
    {
        $value = $server->{$this->column($subsystem, 'paused_until')};

        return $value instanceof Carbon ? $value : null;
    }

    /**
     * @param  array<string, mixed>  $updates
     */
    private function update(Server $server, array $updates): Server
    {
        $server->forceFill($updates)->save();

        return $server->refresh();
    }

    private function column(string $subsystem, string $suffix): string
    {
        return match ($subsystem) {
            self::SUBSYSTEM_STATUS => sprintf('status_refresh_%s', $suffix),
            self::SUBSYSTEM_RUNTIME => sprintf('runtime_refresh_%s', $suffix),
            default => throw new \InvalidArgumentException(sprintf('Unknown refresh subsystem [%s].', $subsystem)),
        };
    }

    private function normalizeError(Throwable $exception): string
    {
        $message = trim($exception->getMessage());

        if ($message === '') {
            $message = $exception::class;
        }

        return mb_substr($message, 0, 500);
    }
}
