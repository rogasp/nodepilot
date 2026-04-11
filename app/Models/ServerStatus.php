<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'server_id',
    'os_name',
    'os_version',
    'kernel_version',
    'uptime_seconds',
    'cpu_load_1',
    'cpu_load_5',
    'cpu_load_15',
    'memory_total_mb',
    'memory_used_mb',
    'disk_total_kb',
    'disk_used_kb',
    'filesystem',
    'mount_point',
    'docker_version',
    'docker_compose_version',
    'collected_at',
])]
class ServerStatus extends Model
{
    protected function casts(): array
    {
        return [
            'uptime_seconds' => 'integer',
            'cpu_load_1' => 'float',
            'cpu_load_5' => 'float',
            'cpu_load_15' => 'float',
            'memory_total_mb' => 'integer',
            'memory_used_mb' => 'integer',
            'disk_total_kb' => 'integer',
            'disk_used_kb' => 'integer',
            'collected_at' => 'datetime',
        ];
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }
}
