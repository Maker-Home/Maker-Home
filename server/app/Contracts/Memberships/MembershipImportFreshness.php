<?php

declare(strict_types=1);

namespace App\Contracts\Memberships;

use App\Models\Memberships\Membership;

/**
 * When the import source last brought a membership it bills (docs/design.md MIG-25, MIG-29), so a screen
 * can say how fresh its dates and standing are while they are read-only here. The imports part knows its
 * runs and binds this; until it does, none was ever brought.
 */
interface MembershipImportFreshness
{
    /**
     * When the source last brought each of some memberships: the end of the last run of a source a live
     * link of whose leads to it, that finished and was not a dry run, of the whole source or one that
     * brought its holder or the payer of the household it covers up to date. A membership this system
     * bills is brought by nobody.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, ?\DateTimeImmutable> By the memberships' row keys; null for one never brought, or billed here.
     */
    public function getLastImportedAt(array $memberships): array;

    /**
     * When the source last brought each of some memberships, whoever bills each now, read as
     * {@see getLastImportedAt()} reads one the source bills: so a membership billed here that the source still
     * gives, as one about to be handed back, is answered too.
     *
     * @param  list<Membership>  $memberships  The memberships.
     * @return array<int, ?\DateTimeImmutable> By the memberships' row keys; null for one never brought.
     */
    public function getLastImportedAtByBiller(array $memberships): array;
}
