<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Registrations\EventWalkInCode;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The references of event walk-in codes to people, for a merge (docs/design.md MEM-14): a code names the
 * instructor who made it, which moves to the person kept.
 */
final readonly class EventWalkInCodeReferenceHolder implements PersonReferenceHolder
{
    /**
     * A merge is never refused for a code.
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
        foreach (EventWalkInCode::PERSON_COLUMNS as $column) {
            foreach (EventWalkInCode::query()->where($column, $merge->from->id)->orderBy('id')->get() as $code) {
                $code->movePerson($column, $merge->from->id, $merge->to->id);
            }
        }
    }
}
