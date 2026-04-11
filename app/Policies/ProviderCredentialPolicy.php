<?php

namespace App\Policies;

use App\Models\ProviderCredential;
use App\Models\User;

class ProviderCredentialPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin();
    }

    public function view(User $user, ProviderCredential $providerCredential): bool
    {
        return $user->isAdmin();
    }

    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    public function update(User $user, ProviderCredential $providerCredential): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user, ProviderCredential $providerCredential): bool
    {
        return $user->isAdmin();
    }
}
