<?php

declare(strict_types=1);

namespace App\Services\TeachingOffers;

use App\Contracts\People\PersonReferenceHolder;
use App\Models\TeachingOffers\TeachingOffer;
use App\Support\People\PersonMerge;
use App\Support\Refusal;

/**
 * The offers to teach's references to people, for a merge (docs/design.md MEM-14): an offer names its
 * instructor and who ended it, and each moves to the person kept. Where both records hold an open offer for
 * one course, or for one class, the later of the two is first ended as withdrawn, so the person kept holds one.
 * While the migration that adds the offers is pending, there is none to move.
 */
final readonly class TeachingOfferReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  TeachingOffers  $offers  Ends the later of two offers.
     * @param  TeachingOfferTables  $tables  Whether the offers are kept yet.
     */
    public function __construct(private TeachingOffers $offers, private TeachingOfferTables $tables) {}

    /**
     * A merge is never refused for an offer to teach.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        return null;
    }

    /**
     * End the later of two open offers for one thing, then move each column that names the person merged.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        if (! $this->tables->areThere()) {
            return;
        }
        $this->offers->beforeMerge($merge->from, $merge->to);
        foreach (TeachingOffer::PERSON_COLUMNS as $column) {
            foreach (TeachingOffer::query()->where($column, $merge->from->id)->orderBy('id')->get() as $offer) {
                $offer->movePerson($column, $merge->from->id, $merge->to->id);
            }
        }
    }
}
