<?php

declare(strict_types=1);

namespace App\Services\DirectorySyncs;

use App\Contracts\People\PersonReferenceHolder;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The channels part's references to people, for a merge (docs/design.md MEM-14): the additions and the
 * refusals of directory syncs, working rows that name a person, move to the person kept. A channel
 * both people have a row of the same type for keeps the kept person's. The next run of each channel
 * works out again who qualifies, by the kept person's account.
 */
final readonly class DirectorySyncsReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  DirectorySyncMemberMarks  $marks  The additions and refusals.
     */
    public function __construct(private DirectorySyncMemberMarks $marks) {}

    /**
     * Nothing of the part stops a merge.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move the merged person's rows to the person kept.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->marks->movePerson($merge->from->id, $merge->to->id);
    }
}
