<?php

declare(strict_types=1);

namespace App\Services\Closures;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Closures\Closure;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The references of closures to people, for a merge (docs/design.md MEM-14): a closure names who declared it
 * and who lifted it, and each moves to the person kept.
 */
final readonly class ClosureReferenceHolder implements PersonReferenceHolder
{
    /**
     * A merge is never refused for a closure.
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
        foreach (Closure::PERSON_COLUMNS as $column) {
            foreach (Closure::query()->where($column, $merge->from->id)->orderBy('id')->get() as $closure) {
                $closure->movePerson($column, $merge->from->id, $merge->to->id);
            }
        }
    }
}
