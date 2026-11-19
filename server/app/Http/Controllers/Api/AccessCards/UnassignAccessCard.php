<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\AccessCards;

use App\Http\Resources\AccessCards\AccessCard;
use App\Models\AccessCards\AccessCard as AccessCardRecord;
use App\Models\People\Person;
use App\Services\AccessCards\AccessCards;

/**
 * Unassign an access card (docs/design.md ACC-6, ACC-18, NTF-9): a member does it from Sign-in and
 * security for a lost card, at any hour, and an admin with the permission does it for anyone, behind a
 * recent reauthentication. The card stops being the person's now, and the row is never assigned again; a
 * second unassign answers as the first and changes nothing. A card of another person than the path's is
 * not found. The person is told on every channel they have.
 */
final readonly class UnassignAccessCard
{
    /**
     * @param  AccessCards  $cards  Unassigns the card.
     */
    public function __construct(private AccessCards $cards) {}

    /**
     * Unassign it.
     *
     * @param  Person  $personId  The person the path named.
     * @param  AccessCardRecord  $accessCardId  Their card the path named.
     */
    public function __invoke(Person $personId, AccessCardRecord $accessCardId): AccessCard
    {
        $card = $this->cards->unassign($accessCardId);

        return AccessCard::of($card, $personId->publicId(), $this->cards->assignerOf($card), $this->cards->assigningKeyOf($card));
    }
}
