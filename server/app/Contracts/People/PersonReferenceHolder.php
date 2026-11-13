<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Support\People\PersonMerge;
use App\Support\People\PersonReferenceHolders;
use App\Support\Refusal;

/**
 * A part that keeps records referring to people, for a merge (docs/design.md MEM-14). Every part with
 * a column referring to `people` registers one in {@see PersonReferenceHolders}, and a test fails a
 * merge that leaves any row referring to the merged person.
 *
 * Each is handed the whole {@see PersonMerge}, whose sign-in survives included: a part that holds what
 * belongs to a sign-in keeps the chosen person's and removes the other's, so the discarded record's
 * password or second factor never opens the kept sign-in.
 */
interface PersonReferenceHolder
{
    /**
     * Why the part cannot take the merge, asked of every holder before anything moves; null when it can.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    public function refusalToMerge(PersonMerge $merge): ?Refusal;

    /**
     * Move every reference to the person merged to the person kept, through each record's audit path,
     * inside the merge's transaction. A row that would then say nothing (a person their own guardian),
     * say twice what another says, or belong to the sign-in not kept is removed, through the audit path
     * too.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    public function moveReferences(PersonMerge $merge): void;
}
