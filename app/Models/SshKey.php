<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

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
    protected static function booted(): void
    {
        static::deleting(function (SshKey $sshKey): void {
            if (! $sshKey->servers()->exists()) {
                return;
            }

            throw new LogicException($sshKey->deleteBlockReason());
        });
    }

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

    public function canBeDeleted(): bool
    {
        return ! $this->servers()->exists();
    }

    public function deleteBlockReason(): string
    {
        $attachedServers = $this->servers()->count();

        return sprintf(
            'This SSH key is attached to %d server%s and cannot be deleted until it is no longer in use.',
            $attachedServers,
            $attachedServers === 1 ? '' : 's',
        );
    }
}
