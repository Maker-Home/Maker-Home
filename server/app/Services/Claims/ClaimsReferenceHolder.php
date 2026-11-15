<?php

declare(strict_types=1);

namespace App\Services\Claims;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\Claims\ClaimInvitation;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The claims part's references to people, for a merge (docs/design.md MEM-14): the person each
 * invitation is for moves to the person kept. Nothing of claims stands in a merge's way.
 */
final readonly class ClaimsReferenceHolder implements PersonReferenceHolder
{
    /**
     * Nothing of claims stands in a merge's way.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move every invitation of the person merged away to the person kept, through the audit path.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        foreach (ClaimInvitation::query()->where('person_id', $merge->from->id)->orderBy('id')->get() as $invitation) {
            $invitation->fill(['person_id' => $merge->to->id]);
            $invitation->save();
        }
    }
}
