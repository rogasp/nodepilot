<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'name',
    'slug',
    'algorithm',
    'fingerprint',
    'public_key',
    'private_key_reference',
    'storage_driver',
    'generated_by_system',
    'is_active',
    'notes',
])]
class SshKey extends Model
{
    protected function casts(): array
    {
        return [
            'generated_by_system' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function servers(): HasMany
    {
        return $this->hasMany(Server::class);
    }
}
