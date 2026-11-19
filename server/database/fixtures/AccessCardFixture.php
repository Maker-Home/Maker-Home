<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Models\AccessCards\AccessCard;
use App\Models\People\Person;
use App\Services\AccessCards\AccessCards;
use App\Support\AccessCards\AccessCardNumber;
use App\Support\ActedBy;

/**
 * Access cards for tests (docs/codingStandards.md, Tests), assigned through the access cards part's
 * service as an operation assigns them, never by writing rows, each with a made-up number of the test's
 * own. The caller sets who is acting.
 */
final readonly class AccessCardFixture
{
    /**
     * @param  AccessCards  $cards  Assigns the cards.
     */
    public function __construct(private AccessCards $cards) {}

    /**
     * A made-up card number nobody holds: twenty digits from the random source.
     */
    public function newNumber(): string
    {
        return sprintf('%010d%010d', random_int(0, 9_999_999_999), random_int(0, 9_999_999_999));
    }

    /**
     * Assign a person a card, assigned by the system.
     *
     * @param  Person  $person  Whose it is.
     * @param  ?string  $number  Its number; a new one when null.
     * @param  ?string  $replacementFor  The public id of the person's card it replaces; null for none.
     *
     * @throws \LogicException When the number is not of a card's shape, or the part refuses the card.
     */
    public function assign(Person $person, ?string $number = null, ?string $replacementFor = null): AccessCard
    {
        $parsed = AccessCardNumber::parse($number ?? $this->newNumber()) ?? throw new \LogicException('A sample card number is of a card\'s shape.');
        $card = $this->cards->assign($person, $parsed, 'Sample card', $replacementFor, ActedBy::system());

        return $card instanceof AccessCard ? $card : throw new \LogicException('The sample card is assigned.');
    }
}
