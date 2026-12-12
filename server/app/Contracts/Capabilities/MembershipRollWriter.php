<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\ImportSourceAbility;
use App\Support\Refusal;

/**
 * The call of {@see ImportSourceAbility::WritesMemberships} (docs/design.md MIG-42, INT-4): makes one
 * person's record at the import source show what this system says it should, in production alone. The
 * core reaches it only through the guard, which refuses it everywhere else before the plugin is asked
 * (OPS-6).
 *
 * It makes three writes and no others, and deletes nothing: a record in force, a record not in force,
 * and a record added. It finds the record first, by the source's id where one is given and else by the
 * email address, and says which it found when asked alone ({@see findMembership()}), takes a record it
 * finds as the person's and never makes a second, and writes nothing where the record already shows what
 * is asked. It sends the source nothing beyond what {@see RollWrite} carries.
 */
interface MembershipRollWriter
{
    /**
     * Make one person's record show what is asked.
     *
     * @param  RollWrite  $write  What the record should show, and how it is found.
     * @return RollWritten|Refusal The record written or found as it should be; a refusal with code
     *                             `unavailable` when the source cannot be reached now, a limit holds, or no
     *                             key to write is set; any other refusal when the source refused the write
     *                             or the record cannot be written as asked.
     */
    public function writeMembership(RollWrite $write): RollWritten|Refusal;

    /**
     * Find the source's id of the record a write would be made to, found exactly as the write finds it, with
     * nothing written: by the source's id where one is given, and else by the email address, held to the
     * person's names. The core asks it before a write by the address, so it can check that no other person
     * here is linked to the record before anything is written to it.
     *
     * @param  RollWrite  $write  The write, and how its record is found.
     * @return string|Refusal|null The record's id; null where none is found; a refusal as the write would
     *                             give one in finding it: `unavailable` when the source cannot be reached
     *                             now, a limit holds, or no key is set; any other refusal for a link that
     *                             leads nowhere, two records of one address, or one under another name.
     */
    public function findMembership(RollWrite $write): string|Refusal|null;
}
