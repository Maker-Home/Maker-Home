<?php

declare(strict_types=1);

namespace App\Services\EventChangeRequests;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\EventChangeRequests\EventChangeRequest;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The references of requests to move or cancel a class to people, for a merge (docs/design.md MEM-14): a
 * request names who asked and who decided it, and each moves to the person kept. One request of a class
 * waits at a time whoever asked it, so a merge never makes two.
 */
final readonly class EventChangeRequestReferenceHolder implements PersonReferenceHolder
{
    /**
     * A merge is never refused for a request.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move each column that names the person merged.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        foreach (EventChangeRequest::PERSON_COLUMNS as $column) {
            foreach (EventChangeRequest::query()->where($column, $merge->from->id)->orderBy('id')->get() as $request) {
                $request->movePerson($column, $merge->from->id, $merge->to->id);
            }
        }
    }
}
