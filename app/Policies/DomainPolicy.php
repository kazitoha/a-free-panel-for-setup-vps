<?php

namespace App\Policies;

use App\Models\Domain;
use App\Models\User;

class DomainPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin() || ($user->isClient() && $user->client !== null);
    }

    public function view(User $user, Domain $domain): bool
    {
        return $user->isAdmin() || ($user->isClient() && $this->owns($user, $domain));
    }

    public function create(User $user): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return $user->isClient()
            && $user->client !== null
            && $user->client->is_active
            && $user->client->canAddDomain();
    }

    public function update(User $user, Domain $domain): bool
    {
        return $user->isAdmin() || ($user->isClient() && $this->owns($user, $domain));
    }

    private function owns(User $user, Domain $domain): bool
    {
        return $user->client_id !== null
            && (int) $domain->client_id === (int) $user->client_id
            && ($user->client?->is_active ?? false);
    }

    public function delete(User $user, Domain $domain): bool
    {
        return $user->isAdmin();
    }

    public function deleteAny(User $user): bool
    {
        return $user->isAdmin();
    }
}
