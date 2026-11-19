<?php

declare(strict_types=1);

namespace App\Services\AccessCards;

use App\Contracts\People\PersonReferenceHolder;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The cards' references to people, for a merge (docs/design.md MEM-14, ACC-6): each card names the
 * person it is assigned to. The merged person's cards move to the person kept, each as it was, so a card
 * the merged person carries goes on being theirs under the record kept, and a card the merged person
 * assigned names the person kept as its assigner. A merge refuses nothing and removes nothing.
 */
final readonly class AccessCardReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  AccessCards  $cards  Moves the cards.
     */
    public function __construct(private AccessCards $cards) {}

    /**
     * Nothing of the cards stands in a merge's way.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * Move the merged person's cards, and the cards they assigned, to the person kept.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $this->cards->moveCards($merge->from, $merge->to);
    }
}
