<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\PersonReferenceHolder;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The admins' notes' references to people, for a merge (docs/design.md MEM-14, ADM-2): a note names the person
 * it is about. The merged person's note moves to the person kept, or is added under the kept person's own
 * where they have one, through the audit path. Nothing refuses a merge.
 */
final readonly class PersonNoteReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  PersonNotes  $notes  The notes, the one place they are written.
     */
    public function __construct(private PersonNotes $notes) {}

    /**
     * Nothing of this stands in a merge's way.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move the merged person's note to the person kept.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->notes->moveForMerge($merge->from, $merge->to);
    }
}
