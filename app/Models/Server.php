<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'name',
    'slug',
    'description',
    'host',
    'port',
    'connection_type',
    'ssh_user',
    'auth_method',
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
            'tags' => 'array',
        ];
    }

    public function actions(): HasMany
    {
        return $this->hasMany(ServerAction::class);
    }

    public function sshKey(): BelongsTo
    {
        return $this->belongsTo(SshKey::class);
    }
}
