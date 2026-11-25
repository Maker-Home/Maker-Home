<?php

declare(strict_types=1);

namespace App\Services\AccessCards;

use App\Models\AccessCards\AccessCard;

/**
 * The access cards assigned now whose numbers are one number once leading zeros and the case of letters
 * are ignored (docs/design.md ACC-4, ACC-6): what stops the upgrade that brings each card's digest to the
 * number's one form. Each card's number is read back from its encrypted column and brought to the form in
 * memory, as that upgrade does, so the cards are found whether or not their digests are in the form yet.
 * Only the cards' ids leave it: never a number, a digest or whose a card is.
 */
final readonly class AccessCardClashes
{
    /**
     * @param  AccessCardNumbers  $numbers  Reads each number back and digests it in its one form.
     */
    public function __construct(
        private AccessCardNumbers $numbers,
    ) {}

    /**
     * The clashing cards in pairs, by their public ids: for each number held by more than one card
     * assigned now, the card assigned first beside each other card of that number, in the order the cards
     * were made. Empty where no two cards clash.
     *
     * @return list<array{0: string, 1: string}>
     */
    public function pairs(): array
    {
        /** @var array<string, list<string>> $byNumber The ids of the cards assigned now, by the digest of their number's one form. */
        $byNumber = [];
        foreach ((new AccessCard)->newQuery()->whereNull('unassigned_at')->orderBy('id')->lazyById() as $card) {
            $byNumber[$this->numbers->digest($this->numbers->numberOf($card))][] = $card->public_id;
        }
        $pairs = [];
        foreach ($byNumber as $ids) {
            foreach (array_slice($ids, 1) as $other) {
                $pairs[] = [$ids[0], $other];
            }
        }

        return $pairs;
    }
}
