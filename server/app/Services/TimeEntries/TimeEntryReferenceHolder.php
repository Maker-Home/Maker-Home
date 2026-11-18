<?php

declare(strict_types=1);

namespace App\Services\TimeEntries;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\TimeEntries\EventTimeEntry;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The references of time entries to people, for a merge (docs/design.md MEM-14, INS-2): an entry names its
 * instructor and who last corrected it, and each moves to the person kept. Where the person kept has an
 * entry at the same meeting already, theirs stands and the one of the person merged is removed, as who
 * teaches a class is.
 */
final readonly class TimeEntryReferenceHolder implements PersonReferenceHolder
{
    /**
     * A merge is never refused for a time entry.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move each column that names the person merged, through the audit path, removing an entry of theirs
     * at a meeting where the person kept has one.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $kept = array_map(intval(...), EventTimeEntry::query()->where('person_id', $merge->to->id)->pluck('meeting_id')->all());
        foreach (EventTimeEntry::query()->where('person_id', $merge->from->id)->orderBy('id')->get()->all() as $entry) {
            if (in_array($entry->meeting_id, $kept, true)) {
                $entry->delete();

                continue;
            }
            $entry->person_id = $merge->to->id;
            $entry->save();
        }
        foreach (EventTimeEntry::query()->where('corrected_by_person_id', $merge->from->id)->orderBy('id')->get()->all() as $entry) {
            $entry->corrected_by_person_id = $merge->to->id;
            $entry->save();
        }
    }
}
