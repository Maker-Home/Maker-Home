<?php

declare(strict_types=1);

namespace App\Services\Services;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Services\ServiceWaitlistEntry;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The waitlists' references to people, for a merge (docs/design.md MEM-14): an entry names its person and
 * who ended it, and each moves to the person kept. Where both records hold an entry not ended at one
 * service, the later of the two is first ended as left, so the person kept holds the earlier.
 */
final readonly class ServiceWaitlistReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  ServiceWaitlists  $waitlists  Ends the later of two entries.
     */
    public function __construct(private ServiceWaitlists $waitlists) {}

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
     * End the later of two entries at one service, then move each column that names the person merged.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->waitlists->beforeMerge($merge->from, $merge->to);
        foreach (ServiceWaitlistEntry::PERSON_COLUMNS as $column) {
            foreach (ServiceWaitlistEntry::query()->where($column, $merge->from->id)->orderBy('id')->get() as $entry) {
                $entry->movePerson($column, $merge->from->id, $merge->to->id);
            }
        }
    }
}
