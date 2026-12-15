<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    private function isActiveAdmin(User $user): bool
    {
        return $user->isAdmin() && ! $user->is_blocked;
    }

    public function viewAny(User $user): bool
    {
        return $this->isActiveAdmin($user);
    }

    public function view(User $user, User $target): bool
    {
        return $this->isActiveAdmin($user) || (int) $user->id === (int) $target->id;
    }

    public function update(User $user, User $target): bool
    {
        return $this->view($user, $target);
    }

    public function delete(User $user, User $target): bool
    {
        return $this->view($user, $target);
    }

    public function uploadBanner(User $user, User $target): bool
    {
        return $this->view($user, $target);
    }

    public function uploadAvatar(User $user, User $target): bool
    {
        return $this->view($user, $target);
    }

    public function create(User $user): bool
    {
        return $this->isActiveAdmin($user);
    }
}
