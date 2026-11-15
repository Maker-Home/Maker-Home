<?php

declare(strict_types=1);

namespace App\Services\Checkouts;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Checkouts\Checkout;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The checkouts' references to people, moved when two records are merged (docs/design.md MEM-14): the
 * payer and the person who started each checkout.
 */
final readonly class CheckoutsReferenceHolder implements PersonReferenceHolder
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
     * Move every reference to the person merged.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        [$from, $to] = [$merge->from->id, $merge->to->id];
        foreach (Checkout::query()->where('person_id', $from)->orWhere('started_by_person_id', $from)->orderBy('id')->get() as $checkout) {
            if ($checkout->person_id === $from) {
                $checkout->person_id = $to;
            }
            if ($checkout->started_by_person_id === $from) {
                $checkout->started_by_person_id = $to;
            }
            $checkout->save();
        }
    }
}
