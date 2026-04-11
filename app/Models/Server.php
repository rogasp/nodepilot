<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'name',
    'slug',
    'description',
    'provisioning_source',
    'provider_server_id',
    'provisioning_state',
    'provider_metadata_json',
    'provider_metadata_refreshed_at',
    'host',
    'port',
    'connection_type',
    'ssh_user',
    'auth_method',
    'runtime_telemetry_transport',
    'runtime_telemetry_token',
    'ssh_key_id',
    'environment',
    'has_docker',
    'is_active',
    'provisioned_at',
    'managed_at',
    'last_seen_at',
    'last_status',
    'status_refresh_state',
    'status_refresh_failures',
    'status_refresh_paused_until',
    'status_refresh_last_failure_at',
    'status_refresh_last_error',
    'runtime_refresh_state',
    'runtime_refresh_failures',
    'runtime_refresh_paused_until',
    'runtime_refresh_last_failure_at',
    'runtime_refresh_last_error',
    'push_reporting_state',
    'push_reporting_failures',
    'push_reporting_paused_until',
    'push_reporting_last_failure_at',
    'push_reporting_last_error',
    'push_reporting_last_reported_at',
    'push_agent_interval_seconds',
    'push_agent_timeout_seconds',
    'push_agent_max_backoff_seconds',
    'push_agent_paused_poll_seconds',
    'push_agent_version',
    'push_agent_last_reported_settings_revision',
    'push_agent_last_sync_at',
    'push_agent_last_collection_duration_ms',
    'push_agent_last_collection_complete',
    'push_agent_last_collection_errors_json',
    'push_agent_last_reported_state',
    'push_agent_last_reported_paused',
    'tags',
])]
class Server extends Model
{
    protected function casts(): array
    {
        return [
            'port' => 'integer',
            'has_docker' => 'boolean',
            'is_active' => 'boolean',
            'provisioned_at' => 'datetime',
            'managed_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'runtime_telemetry_token' => 'encrypted',
            'provider_metadata_json' => 'array',
            'provider_metadata_refreshed_at' => 'datetime',
            'status_refresh_failures' => 'integer',
            'status_refresh_paused_until' => 'datetime',
            'status_refresh_last_failure_at' => 'datetime',
            'runtime_refresh_failures' => 'integer',
            'runtime_refresh_paused_until' => 'datetime',
            'runtime_refresh_last_failure_at' => 'datetime',
            'push_reporting_failures' => 'integer',
            'push_reporting_paused_until' => 'datetime',
            'push_reporting_last_failure_at' => 'datetime',
            'push_reporting_last_reported_at' => 'datetime',
            'push_agent_interval_seconds' => 'integer',
            'push_agent_timeout_seconds' => 'integer',
            'push_agent_max_backoff_seconds' => 'integer',
            'push_agent_paused_poll_seconds' => 'integer',
            'push_agent_last_sync_at' => 'datetime',
            'push_agent_last_collection_duration_ms' => 'integer',
            'push_agent_last_collection_complete' => 'boolean',
            'push_agent_last_collection_errors_json' => 'array',
            'push_agent_last_reported_paused' => 'boolean',
            'tags' => 'array',
        ];
    }

    public function matchesRuntimeTelemetryToken(?string $token): bool
    {
        $configuredToken = $this->runtime_telemetry_token;

        return is_string($configuredToken)
            && $configuredToken !== ''
            && is_string($token)
            && $token !== ''
            && hash_equals($configuredToken, $token);
    }

    public function actions(): HasMany
    {
        return $this->hasMany(ServerAction::class);
    }

    public function statuses(): HasMany
    {
        return $this->hasMany(ServerStatus::class);
    }

    public function containerSnapshots(): HasMany
    {
        return $this->hasMany(ContainerSnapshot::class);
    }

    public function dockerProjects(): HasMany
    {
        return $this->hasMany(DockerProject::class);
    }

    public function latestStatusSnapshot(): HasOne
    {
        return $this->hasOne(ServerStatus::class)->latestOfMany('collected_at');
    }

    public function sshKey(): BelongsTo
    {
        return $this->belongsTo(SshKey::class);
    }
}
