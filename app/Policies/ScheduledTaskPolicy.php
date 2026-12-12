<?php

namespace App\Policies;

use App\Models\ScheduledTask;
use App\Models\User;

class ScheduledTaskPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, ScheduledTask $scheduledTask): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    public function update(User $user, ScheduledTask $scheduledTask): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user, ScheduledTask $scheduledTask): bool
    {
        return $user->isAdmin();
    }

    public function deleteAny(User $user): bool
    {
        return $user->isAdmin();
    }
}
