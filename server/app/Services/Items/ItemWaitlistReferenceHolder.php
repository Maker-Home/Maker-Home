<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Items\ItemWaitlistEntry;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The waitlists' references to people, for a merge (docs/design.md MEM-14): an entry names its person and
 * who ended it, and each moves to the person kept. Where both records hold an entry not ended at one
 * item, the later of the two is first ended as left, so the person kept holds the earlier.
 */
final readonly class ItemWaitlistReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  ItemWaitlists  $waitlists  Ends the later of two entries.
     */
    public function __construct(private ItemWaitlists $waitlists) {}

    /**
     * A merge is never refused for an entry on a waitlist.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * End the later of two entries at one item, then move each column that names the person merged.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->waitlists->beforeMerge($merge->from, $merge->to);
        foreach (ItemWaitlistEntry::PERSON_COLUMNS as $column) {
            foreach (ItemWaitlistEntry::query()->where($column, $merge->from->id)->orderBy('id')->get() as $entry) {
                $entry->movePerson($column, $merge->from->id, $merge->to->id);
            }
        }
    }
}
