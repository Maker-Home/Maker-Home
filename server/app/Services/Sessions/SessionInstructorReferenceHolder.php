<?php

declare(strict_types=1);

namespace App\Services\Sessions;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Sessions\SessionInstructor;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * Who teaches each session, as a holder of references to people (docs/design.md MEM-14, EVT-11): a merge
 * moves each session the person merged teaches to the person kept, so what being its instructor gives carries
 * over, and removes the row where the person kept teaches it already.
 */
final readonly class SessionInstructorReferenceHolder implements PersonReferenceHolder
{
    /**
     * Nothing of who teaches a session stands in a merge's way.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function checkMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move each row of the person merged to the person kept, through the audit path, or remove it where
     * the person kept teaches that session already.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $kept = array_map(intval(...), SessionInstructor::query()->where('person_id', $merge->to->id)->pluck('session_id')->all());
        foreach (SessionInstructor::query()->where('person_id', $merge->from->id)->orderBy('id')->get()->all() as $row) {
            if (in_array($row->session_id, $kept, true)) {
                $row->delete();

                continue;
            }
            $row->person_id = $merge->to->id;
            $row->save();
        }
    }
}
