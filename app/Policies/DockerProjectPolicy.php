<?php

namespace App\Policies;

use App\Models\DockerProject;
use App\Models\User;

class DockerProjectPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin() || $user->isViewer();
    }

    public function view(User $user, DockerProject $dockerProject): bool
    {
        return $user->isAdmin() || $user->isViewer();
    }

    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    public function update(User $user, DockerProject $dockerProject): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user, DockerProject $dockerProject): bool
    {
        return $user->isAdmin();
    }
}
