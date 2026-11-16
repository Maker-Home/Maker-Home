<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Registrations\EventWaitlistEntry;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The waitlists' references to people, for a merge (docs/design.md MEM-14): a place names its person and
 * who ended it, and each moves to the person kept. Where both records hold a place not ended at one
 * event, the later of the two is first ended as left, so the person kept holds one.
 */
final readonly class WaitlistReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  Waitlists  $waitlists  Ends the later of two places.
     */
    public function __construct(private Waitlists $waitlists) {}

    /**
     * A merge is never refused for a place on a waitlist.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * End the later of two places at one event, then move each column that names the person merged.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->waitlists->beforeMerge($merge->from, $merge->to);
        foreach (EventWaitlistEntry::PERSON_COLUMNS as $column) {
            foreach (EventWaitlistEntry::query()->where($column, $merge->from->id)->orderBy('id')->get() as $entry) {
                $entry->movePerson($column, $merge->from->id, $merge->to->id);
            }
        }
    }
}
