<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'server_id',
    'name',
    'path',
    'compose_file',
    'is_managed',
    'last_deployed_at',
])]
class DockerProject extends Model
{
    protected function casts(): array
    {
        return [
            'is_managed' => 'boolean',
            'last_deployed_at' => 'datetime',
        ];
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function containerSnapshots(): HasMany
    {
        return $this->hasMany(ContainerSnapshot::class);
    }
}
