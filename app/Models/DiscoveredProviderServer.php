<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'provider_key',
    'provider_server_id',
    'server_name',
    'preferred_host',
    'public_ipv4',
    'public_ipv6',
    'region',
    'image',
    'instance_type',
    'provider_status',
    'provider_metadata_json',
    'first_discovered_at',
    'last_seen_at',
    'resolved_at',
    'resolution',
    'adopted_server_id',
])]
class DiscoveredProviderServer extends Model
{
    public function casts(): array
    {
        return [
            'provider_metadata_json' => 'array',
            'first_discovered_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->whereNull('resolved_at');
    }

    public function adoptedServer(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'adopted_server_id');
    }
}
