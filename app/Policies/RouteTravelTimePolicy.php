<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\RouteTravelTime;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class RouteTravelTimePolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:RouteTravelTime');
    }

    public function view(AuthUser $authUser, RouteTravelTime $routeTravelTime): bool
    {
        return $authUser->can('View:RouteTravelTime');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:RouteTravelTime');
    }

    public function update(AuthUser $authUser, RouteTravelTime $routeTravelTime): bool
    {
        return $authUser->can('Update:RouteTravelTime');
    }

    public function delete(AuthUser $authUser, RouteTravelTime $routeTravelTime): bool
    {
        return $authUser->can('Delete:RouteTravelTime');
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('DeleteAny:RouteTravelTime');
    }

    public function restore(AuthUser $authUser, RouteTravelTime $routeTravelTime): bool
    {
        return $authUser->can('Restore:RouteTravelTime');
    }

    public function forceDelete(AuthUser $authUser, RouteTravelTime $routeTravelTime): bool
    {
        return $authUser->can('ForceDelete:RouteTravelTime');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:RouteTravelTime');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:RouteTravelTime');
    }

    public function replicate(AuthUser $authUser, RouteTravelTime $routeTravelTime): bool
    {
        return $authUser->can('Replicate:RouteTravelTime');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:RouteTravelTime');
    }
}
