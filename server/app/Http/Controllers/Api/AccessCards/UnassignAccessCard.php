<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\AccessCards;

use App\Http\Resources\AccessCards\AccessCard;
use App\Models\AccessCards\AccessCard as AccessCardRecord;
use App\Models\People\Person;
use App\Services\AccessCards\AccessCards;

/**
 * Unassign an access card (ACC-6, ACC-18, NTF-9): the card stops being the person's now, and the row is
 * never assigned again; a second unassign answers as the first and changes nothing. A card of another
 * person than the path's is not found. The person is told on every channel they have.
 */
final readonly class UnassignAccessCard
{
    /**
     * @param  AccessCards  $cards  Unassigns the card.
     */
    public function __construct(private AccessCards $cards) {}

    /** Unassign the path's card and answer it as it now stands. */
    public function __invoke(Person $personId, AccessCardRecord $accessCardId): AccessCard
    {
        $card = $this->cards->unassign($accessCardId);

        return AccessCard::of($card, $personId->publicId(), $this->cards->assignerOf($card), $this->cards->assigningKeyOf($card));
    }
}
