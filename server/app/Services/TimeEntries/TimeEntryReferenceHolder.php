<?php

declare(strict_types=1);

namespace App\Services\TimeEntries;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\TimeEntries\TimeEntry;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The references of time entries to people, for a merge (docs/design.md MEM-14, INS-2): an entry names its
 * instructor and who last corrected it, and each moves to the person kept. Where the person kept has an
 * entry at the same session already, theirs stands and the one of the person merged is removed, as who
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
    public function checkMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move each column that names the person merged, through the audit path, removing an entry of theirs
     * at a class where the person kept has one.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $kept = array_map(intval(...), TimeEntry::query()->where('person_id', $merge->to->id)->pluck('session_id')->all());
        foreach (TimeEntry::query()->where('person_id', $merge->from->id)->orderBy('id')->get()->all() as $entry) {
            if (in_array($entry->session_id, $kept, true)) {
                $entry->delete();

                continue;
            }
            $entry->person_id = $merge->to->id;
            $entry->save();
        }
        foreach (TimeEntry::query()->where('corrected_by_person_id', $merge->from->id)->orderBy('id')->get()->all() as $entry) {
            $entry->corrected_by_person_id = $merge->to->id;
            $entry->save();
        }
    }
}
