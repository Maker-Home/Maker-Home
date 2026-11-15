<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\People\PersonRelationships;
use App\Contracts\PermissionAnswer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Whether a caller may read the list of memberships, and whose memberships it shows them
 * (docs/design.md ADM-1, API-5, SEC-10, R129): the one answer for the list itself and for a membership's
 * place in it.
 *
 * Every field of a membership, and so every field a filter or the order reads, is of the visibility class
 * `account`, so the list is refused, filtered or not, to a caller who may not see that class for
 * everyone, naming the permission that would show it: its rows would otherwise be empty objects whose
 * count tells the caller what the rows do not. The refusal is counted as a security event, as the API
 * layer's permission step counts its own (SEC-28), once the operation's transaction has ended, so its
 * rollback does not take the count. A membership names its holder whole, so a caller who may not see
 * every name is shown only the memberships of the people they may name: none for a key, which no
 * relationship reaches, and for a person only those of the people related to them, asked of each alone.
 */
final readonly class MembershipListSight
{
    /**
     * @param  PermissionAnswer  $permissions  Whether the caller may see a class for everyone.
     * @param  RefusedPermissions  $refusals  Counts a refusal as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     * @param  PersonRelationships  $relationships  The only people a caller who may not name everyone may name.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
        private PersonRelationships $relationships,
    ) {}

    /**
     * Whether the caller may read the list.
     *
     * @param  Caller  $caller  The caller.
     * @return true|Refusal A refusal with code `permissionMissing` for a caller who may not see the fields
     *                      of every membership, or `secondFactorNeeded` where only their roles would let
     *                      them and those powers are not live.
     */
    public function mayRead(Caller $caller): true|Refusal
    {
        $everyone = $this->permissions->holdsForEveryRecord($caller, VisibilityClass::Account->seenWith());
        if ($everyone !== true) {
            $this->after->run(function () use ($caller): void {
                $this->refusals->refusedPermission($caller->logName());
            });

            return $everyone;
        }

        return true;
    }

    /**
     * The people whose memberships the caller is shown: null for every one.
     *
     * @param  Caller  $caller  The caller.
     * @return ?list<Person>
     */
    public function shownHolders(Caller $caller): ?array
    {
        if ($this->permissions->holdsForEveryRecord($caller, VisibilityClass::Name->seenWith()) === true) {
            return null;
        }
        if ($caller->personId === null) {
            return [];
        }

        return array_values(array_filter($this->relationships->near($caller->personId),
            fn (Person $holder): bool => in_array(VisibilityClass::Name, $this->permissions->visibleClasses($caller, $holder->publicId()), true)));
    }
}
