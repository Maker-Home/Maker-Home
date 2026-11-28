<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\RateLimits\RefusedPermissions;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Whose money a list of every payer's records shows a caller, and so whose a record's place in it shows
 * (docs/design.md ADM-1, PAY-5, R129, SEC-10, SEC-28): the one answer for such a list itself and for the read
 * of a record's neighbors in it, so the two cannot part. Each row names its payer whole and is the payer's
 * money, so the list is given only to a caller who sees the money and the name of everyone
 * ({@see PayerSight::forEveryone()}): its rows would otherwise be left out one by one, and their count would
 * tell what the rows do not. Any other caller is refused, naming the permission that would show the first it
 * lacks, and the refusal is counted as a security event once the operation's transaction has ended, so its
 * rollback does not take the count back.
 */
final readonly class PayerListSight
{
    /**
     * @param  PayerSight  $sight  Whether the caller sees every payer's money and name.
     * @param  RefusedPermissions  $refusals  Counts a refusal as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     */
    public function __construct(
        private PayerSight $sight,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
    ) {}

    /**
     * The refusal of a caller who may not be given every payer's records, before anything of the list is
     * read, counted; null for a caller who may.
     *
     * @param  Caller  $caller  Who is calling.
     * @return ?Refusal A refusal with code `permissionMissing` naming the permission that would show the first
     *                  class the caller does not see for everyone, money before the name, or
     *                  `secondFactorNeeded` where only their roles would let them and those powers are not live.
     */
    public function refusal(Caller $caller): ?Refusal
    {
        $everyone = $this->sight->forEveryone($caller);
        if ($everyone === true) {
            return null;
        }
        $this->after->run(function () use ($caller): void {
            $this->refusals->refusedPermission($caller->logName());
        });

        return $everyone;
    }
}
