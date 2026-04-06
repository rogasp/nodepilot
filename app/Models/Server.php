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
    'last_seen_at',
    'last_status',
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
            'last_seen_at' => 'datetime',
            'runtime_telemetry_token' => 'encrypted',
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
