<?php

declare(strict_types=1);

namespace App\Services\Queues;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Queues\QueueItemNote;
use App\Models\Queues\QueueItemTake;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The queues' references to people, for a merge (docs/design.md MEM-14, QUE-2): who took an item and who
 * wrote a note. Both move to the person kept, through each record's audit path, so the person kept still
 * holds the items the merged record took and is named on the notes it wrote. One item has one take at
 * most, so a take never says twice what another says.
 */
final readonly class QueuesReferenceHolder implements PersonReferenceHolder
{
    /**
     * Nothing here stops a merge.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move every take and note of the person merged.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        [$from, $to] = [$merge->from->id, $merge->to->id];
        foreach (QueueItemTake::query()->where('person_id', $from)->orderBy('id')->get() as $take) {
            $take->person_id = $to;
            $take->save();
        }
        foreach (QueueItemNote::query()->where('person_id', $from)->orderBy('id')->get() as $note) {
            $note->person_id = $to;
            $note->save();
        }
    }
}
