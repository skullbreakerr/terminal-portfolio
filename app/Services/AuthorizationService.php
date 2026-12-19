<?php

namespace App\Services;

use App\Models\PlaceAssignment;
use App\Models\SessionOccurrence;
use App\Models\User;
use App\Models\UserHierarchy;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class AuthorizationService
{
    public function visiblePlaceIds(User $actor): ?array
    {
        if ($actor->isAdmin()) {
            return null; // unrestricted
        }

        return $actor->activePlaceIds();
    }

    public function visibleDescendantUserIds(User $actor): array
    {
        $visited = [$actor->id];
        $queue = [$actor->id];

        while (! empty($queue)) {
            $current = array_shift($queue);
            $children = UserHierarchy::where('manager_user_id', $current)
                ->pluck('child_user_id')
                ->all();

            foreach ($children as $childId) {
                if (! in_array($childId, $visited, true)) {
                    $visited[] = $childId;
                    $queue[] = $childId;
                }
            }
        }

        return $visited;
    }

    public function assertCanAccessPlace(User $actor, int $placeId): void
    {
        if ($actor->isAdmin()) {
            return;
        }

        $allowed = PlaceAssignment::where('user_id', $actor->id)
            ->where('place_id', $placeId)
            ->where('is_active', true)
            ->exists();

        if (! $allowed) {
            throw new AccessDeniedHttpException('You are not authorized for this place.');
        }
    }

    public function assertCanManagePlace(User $actor, int $placeId): void
    {
        if ($actor->isAdmin()) {
            return;
        }

        if ($actor->hasRole('SUB_ADMIN')) {
            $this->assertCanAccessPlace($actor, $placeId);
            return;
        }

        throw new AccessDeniedHttpException('Only Admin or assigned Sub-admin can manage places.');
    }

    public function assertCanManageUser(User $actor, User $target, ?string $requestedRole = null): void
    {
        if ($actor->isAdmin()) {
            return;
        }

        if ($actor->hasRole('SUB_ADMIN')) {
            if ($requestedRole && in_array($requestedRole, ['ADMIN', 'SUB_ADMIN'], true)) {
                throw new AccessDeniedHttpException('Sub-admin cannot assign ADMIN or SUB_ADMIN roles.');
            }

            if ($target->exists && $target->hasRole('ADMIN', 'SUB_ADMIN') && $target->id !== $actor->id) {
                throw new AccessDeniedHttpException('Sub-admin cannot modify Admin or peer Sub-admin accounts.');
            }

            if ($target->exists) {
                $actorPlaces = $actor->activePlaceIds();
                $targetPlaces = $target->activePlaceIds();
                $descendants = $this->visibleDescendantUserIds($actor);

                $sharesPlace = count(array_intersect($actorPlaces, $targetPlaces)) > 0;
                $isDescendant = in_array($target->id, $descendants, true);

                if (! $sharesPlace && ! $isDescendant && $target->id !== $actor->id) {
                    throw new AccessDeniedHttpException('Target user is outside your assigned place/hierarchy scope.');
                }
            }
            return;
        }

        throw new AccessDeniedHttpException('Insufficient permissions to manage users.');
    }

    public function assertCanMarkAttendance(User $actor, SessionOccurrence $occurrence): void
    {
        if ($actor->isAdmin()) {
            return;
        }

        if ($actor->hasRole('SUB_ADMIN', 'EMPLOYEE')) {
            $this->assertCanAccessPlace($actor, $occurrence->place_id);
            return;
        }

        throw new AccessDeniedHttpException('Members cannot mark attendance for others.');
    }

    public function assertCanApproveOccurrence(User $actor, SessionOccurrence $occurrence, int $subjectUserId): void
    {
        if ($subjectUserId === $actor->id) {
            throw new AccessDeniedHttpException('You cannot approve or reject your own attendance submission.');
        }

        if (! $actor->canApproveInPlace($occurrence->place_id)) {
            throw new AccessDeniedHttpException('You do not have reviewer authorization for this place.');
        }
    }

    public function assertHierarchyNoCycle(int $childUserId, int $managerUserId): void
    {
        if ($childUserId === $managerUserId) {
            throw new UnprocessableEntityHttpException('A user cannot report to themselves.');
        }

        // Walk upward from managerUserId; if we ever reach childUserId, assigning manager creates a cycle.
        $current = $managerUserId;
        $visited = [$childUserId];

        while ($current !== null) {
            if (in_array($current, $visited, true)) {
                throw new UnprocessableEntityHttpException('Invalid reporting hierarchy: cycle detected.');
            }
            $visited[] = $current;
            $current = UserHierarchy::where('child_user_id', $current)->value('manager_user_id');
        }
    }
}
