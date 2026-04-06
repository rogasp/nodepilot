<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'server_id',
    'docker_project_id',
    'container_name',
    'container_id',
    'image',
    'state',
    'status_text',
    'ports_json',
    'collected_at',
])]
class ContainerSnapshot extends Model
{
    protected function casts(): array
    {
        return [
            'docker_project_id' => 'integer',
            'ports_json' => 'array',
            'collected_at' => 'datetime',
        ];
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function dockerProject(): BelongsTo
    {
        return $this->belongsTo(DockerProject::class);
    }
}
