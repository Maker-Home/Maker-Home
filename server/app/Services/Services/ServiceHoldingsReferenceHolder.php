<?php

declare(strict_types=1);

namespace App\Services\Services;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Services\ServiceHolding;
use App\Models\Services\UnitRelease;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The holdings' references to people, for a merge (docs/design.md MEM-14): a holding names its holder, its
 * payer and the admin who assigned it, and the confirming that a unit was found empty names the admin who
 * confirmed it. Each moves to the person kept. Nothing of a holding stands in a merge's way, and nothing is
 * removed.
 */
final readonly class ServiceHoldingsReferenceHolder implements PersonReferenceHolder
{
    /**
     * Nothing of holdings stands in a merge's way.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move each column that names the person merged to the person kept, through the audit path.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        foreach (ServiceHolding::PERSON_COLUMNS as $column) {
            foreach (ServiceHolding::query()->where($column, $merge->from->id)->orderBy('id')->get() as $holding) {
                $holding->movePerson($column, $merge->from->id, $merge->to->id);
            }
        }
        foreach (UnitRelease::query()->where('confirmed_by_person_id', $merge->from->id)->orderBy('id')->get() as $release) {
            $release->movePersonReference('confirmed_by_person_id', $merge);
        }
    }
}
