<?php

declare(strict_types=1);

namespace App\Support\SignIn;

/**
 * The reauthentications given for one call that the call is about to use (docs/design.md SEC-59): the API layer's
 * reauthentication step names each here, and the claim that it is used is written as the call's own
 * transaction commits, so a call that is refused or fails afterwards leaves its reauthentication unused.
 *
 * One per process, held in memory: a reauthentication named here and not used by the next commit is dropped when
 * that transaction rolls back or the request ends.
 */
final class PendingReauthenticationUses
{
    /** @var list<int> The row keys of the reauthentications to mark used. */
    private array $reauthenticationIds = [];

    /**
     * Name a reauthentication the call will use.
     *
     * @param  int  $reauthenticationId  The reauthentication's row key.
     */
    public function add(int $reauthenticationId): void
    {
        $this->reauthenticationIds[] = $reauthenticationId;
    }

    /**
     * Take every reauthentication named, and forget them.
     *
     * @return list<int>
     */
    public function take(): array
    {
        $taken = $this->reauthenticationIds;
        $this->reauthenticationIds = [];

        return $taken;
    }
}
