<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\MapVersion;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Authorizes draft map authoring vs. Administrator-only publishing of MapVersions.
 */
class MapVersionPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canAuthorDrafts($user);
    }

    public function view(User $user, MapVersion $mapVersion): bool
    {
        return $this->canAuthorDrafts($user);
    }

    public function manageDrafts(User $user): bool
    {
        return $this->canAuthorDrafts($user);
    }

    public function publish(User $user, MapVersion $mapVersion): Response
    {
        if ($user->is_active && $user->isAdmin()) {
            return Response::allow();
        }

        return Response::deny(
            'Only an Administrator can publish a map version. Map Editors can save and edit drafts only.'
        );
    }

    private function canAuthorDrafts(User $user): bool
    {
        return (bool) $user->is_active && $user->hasRole(UserRole::Admin, UserRole::MapEditor);
    }
}
