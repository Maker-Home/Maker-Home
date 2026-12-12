<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\Authorizer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\VisibilityClass;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Whose money a list of every payer's records shows a caller, and so whose a record's place in it shows
 * (docs/design.md ADM-1, PAY-5, R129, SEC-10, SEC-28): the one answer for such a list itself and for the read
 * of a record's neighbors in it, so the two cannot part. Each row names its payer whole and is the payer's
 * money, so the list is given only to a caller who sees the money of everyone and holds the permission to view people
 * ({@see PayerVisibility::forEveryone()}): its rows would otherwise be left out one by one, and their count would
 * tell what the rows do not. Any other caller is refused, naming the permission that would show the first it
 * lacks, and the refusal is counted as a security event once the operation's transaction has ended, so its
 * rollback does not take the count back.
 */
final readonly class PayerListVisibility
{
    /**
     * @param  PayerVisibility  $visibility  Whether the caller sees every payer's money.
     * @param  Authorizer  $permissions  Whether the caller sees a class a filter reads for everyone.
     * @param  RefusedPermissions  $refusals  Counts a refusal as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     */
    public function __construct(
        private PayerVisibility $visibility,
        private Authorizer $permissions,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
    ) {}

    /**
     * The refusal of a caller who may not be given every payer's records, before anything of the list is
     * read, counted; null for a caller who may.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<VisibilityClass>  $filtered  The classes of the payers' fields the filters sent read, which the
     *                                           caller must see of everyone too, so no filter tells of a field the
     *                                           rows would not show them.
     * @return ?Refusal A refusal with code `permissionMissing` naming the permission that would show the first
     *                  class the caller does not see for everyone, money first, or
     *                  `secondFactorNeeded` where only their roles would let them and those powers are not live.
     */
    public function refusal(Caller $caller, array $filtered = []): ?Refusal
    {
        $everyone = $this->visibility->forEveryone($caller);
        foreach ($filtered as $class) {
            if ($everyone !== true) {
                break;
            }
            $everyone = $this->permissions->checkAllRecords($caller, $class->getVisibilityPermission());
        }
        if ($everyone === true) {
            return null;
        }
        $this->after->run(function () use ($caller): void {
            $this->refusals->countPermissionRefusal($caller->logName());
        });

        return $everyone;
    }
}
