<?php

declare(strict_types=1);

namespace App\Services\Purchases;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Purchases\Purchase;
use App\Models\Purchases\PurchaseLine;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The purchases' references to people, moved when two records are merged (docs/design.md MEM-14): the
 * buyer and the person who started each purchase, and the person a line of one is for.
 */
final readonly class PurchasesReferenceHolder implements PersonReferenceHolder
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
        foreach (Purchase::query()->where('buyer_person_id', $from)->orWhere('started_by_person_id', $from)->orderBy('id')->get() as $purchase) {
            if ($purchase->buyer_person_id === $from) {
                $purchase->buyer_person_id = $to;
            }
            if ($purchase->started_by_person_id === $from) {
                $purchase->started_by_person_id = $to;
            }
            $purchase->save();
        }
        foreach (PurchaseLine::query()->where('person_id', $from)->orderBy('id')->get() as $line) {
            $line->person_id = $to;
            $line->save();
        }
    }
}
