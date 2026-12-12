<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\Authorizer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\VisibilityClass;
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
 * rollback does not take the count. A membership's holder is a mention, which hides no row.
 */
final readonly class MembershipListVisibility
{
    /**
     * @param  Authorizer  $permissions  Whether the caller may see a class for everyone.
     * @param  RefusedPermissions  $refusals  Counts a refusal as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     */
    public function __construct(
        private Authorizer $permissions,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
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
        $everyone = $this->permissions->checkAllRecords($caller, VisibilityClass::Account->getVisibilityPermission());
        if ($everyone !== true) {
            $this->after->run(function () use ($caller): void {
                $this->refusals->countPermissionRefusal($caller->logName());
            });

            return $everyone;
        }

        return true;
    }
}
