<?php

namespace App\Domain\Actions;

use App\Models\Server;
use App\Models\ServerAction;
use App\Models\User;
use Carbon\CarbonInterface;

class AuditLogService
{
    public function start(
        ?User $user,
        Server $server,
        string $actionType,
        string $targetType,
        string $targetName,
        ?array $parameters = null,
    ): ServerAction {
        return ServerAction::create([
            'server_id' => $server->id,
            'user_id' => $user?->id,
            'action_type' => $actionType,
            'target_type' => $targetType,
            'target_name' => $targetName,
            'parameters_json' => $parameters,
            'status' => ServerAction::STATUS_RUNNING,
            'started_at' => now(),
        ]);
    }

    public function markRunning(ServerAction $serverAction): ServerAction
    {
        $serverAction->forceFill([
            'status' => ServerAction::STATUS_RUNNING,
            'finished_at' => null,
            'duration_ms' => null,
        ])->save();

        return $serverAction->refresh();
    }

    public function markSucceeded(ServerAction $serverAction, ?string $output = null): ServerAction
    {
        $finishedAt = now();

        $serverAction->forceFill([
            'status' => ServerAction::STATUS_SUCCEEDED,
            'output_text' => $output ?? $serverAction->output_text,
            'finished_at' => $finishedAt,
            'duration_ms' => $this->durationMs($serverAction, $finishedAt),
        ])->save();

        return $serverAction->refresh();
    }

    public function markPending(ServerAction $serverAction, ?string $error = null, ?string $output = null): ServerAction
    {
        $serverAction->forceFill([
            'status' => ServerAction::STATUS_PENDING,
            'error_text' => $error ?? $serverAction->error_text,
            'output_text' => $output ?? $serverAction->output_text,
            'finished_at' => null,
            'duration_ms' => null,
        ])->save();

        return $serverAction->refresh();
    }

    public function markFailed(ServerAction $serverAction, ?string $error = null, ?string $output = null): ServerAction
    {
        $finishedAt = now();

        $serverAction->forceFill([
            'status' => ServerAction::STATUS_FAILED,
            'error_text' => $error ?? $serverAction->error_text,
            'output_text' => $output ?? $serverAction->output_text,
            'finished_at' => $finishedAt,
            'duration_ms' => $this->durationMs($serverAction, $finishedAt),
        ])->save();

        return $serverAction->refresh();
    }

    public function appendOutput(ServerAction $serverAction, string $chunk): ServerAction
    {
        return $this->appendText($serverAction, 'output_text', $chunk);
    }

    public function appendError(ServerAction $serverAction, string $chunk): ServerAction
    {
        return $this->appendText($serverAction, 'error_text', $chunk);
    }

    private function appendText(ServerAction $serverAction, string $column, string $chunk): ServerAction
    {
        if ($chunk === '') {
            return $serverAction;
        }

        $serverAction->refresh();

        $existing = $serverAction->{$column};

        $serverAction->forceFill([
            $column => (is_string($existing) ? $existing : '').$chunk,
        ])->save();

        return $serverAction->refresh();
    }

    private function durationMs(ServerAction $serverAction, CarbonInterface $finishedAt): ?int
    {
        if (! $serverAction->started_at instanceof CarbonInterface) {
            return null;
        }

        return max(1, $serverAction->started_at->diffInMilliseconds($finishedAt));
    }
}
