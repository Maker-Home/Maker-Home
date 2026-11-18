<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Events\EventInstructor;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * Who teaches each event, as a holder of references to people (docs/design.md MEM-14, EVT-11): a merge
 * moves each event the person merged teaches to the person kept, so what being its instructor gives carries
 * over, and removes the row where the person kept teaches it already.
 */
final readonly class EventInstructorReferenceHolder implements PersonReferenceHolder
{
    /**
     * Nothing of who teaches an event stands in a merge's way.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move each row of the person merged to the person kept, through the audit path, or remove it where
     * the person kept teaches that event already.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $kept = array_map(intval(...), EventInstructor::query()->where('person_id', $merge->to->id)->pluck('event_id')->all());
        foreach (EventInstructor::query()->where('person_id', $merge->from->id)->orderBy('id')->get()->all() as $row) {
            if (in_array($row->event_id, $kept, true)) {
                $row->delete();

                continue;
            }
            $row->person_id = $merge->to->id;
            $row->save();
        }
    }
}
