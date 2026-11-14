<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Agreements\AgreementSignature;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The agreements part's references to people, for a merge (docs/design.md MEM-14): each signature names
 * the person it is for and the guardian who signed, and both move to the person kept. A signature is
 * evidence and is never removed, so a merge refuses nothing and removes nothing.
 */
final readonly class AgreementReferenceHolder implements PersonReferenceHolder
{
    /**
     * Nothing of agreements stands in a merge's way.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move the person each signature is for, and its guardian, to the person kept.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        [$from, $to] = [$merge->from->id, $merge->to->id];
        foreach (['person_id', 'guardian_person_id'] as $column) {
            foreach (AgreementSignature::query()->where($column, $from)->orderBy('id')->get() as $signature) {
                $signature->movePersonReference($column, $to);
            }
        }
    }
}
