<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\AccessCards;

use App\Http\Requests\AccessCards\AssignAccessCardRequest;
use App\Http\Resources\AccessCards\AccessCard;
use App\Models\People\Person;
use App\Services\AccessCards\AccessCards;
use App\Services\People\CallingPerson;
use App\Support\Refusal;

/**
 * Assign an access card to a person, or replace one of theirs with it (docs/design.md ACC-6, ACC-18,
 * D195, D273, NTF-9). An admin's page of a person calls it, once a reader at the desk has typed the
 * number of a blank card held to it, and so does an orientation's instructor at the end of the class. A
 * person may hold several cards, and a new one unassigns no other unless it names the one it replaces,
 * which is unassigned in the same step. A card assigned to someone else is refused in words that do not
 * say to whom, and a child on a plan who has never signed in is given none. The person is told on every
 * channel they have, and the caller is kept as the person who assigned it. It takes no idempotency key: a repeat for the same person answers the card as it
 * stands and does nothing twice.
 */
final readonly class AssignAccessCard
{
    /**
     * @param  AccessCards  $cards  Assigns the card.
     * @param  CallingPerson  $calling  Who assigns it.
     */
    public function __construct(
        private AccessCards $cards,
        private CallingPerson $calling,
    ) {}

    /**
     * Assign it.
     *
     * @param  AssignAccessCardRequest  $request  The number, the name and the card replaced.
     * @param  Person  $personId  The person the path named.
     * @return AccessCard|Refusal A refusal with code `accessCardTaken` where the card is someone else's,
     *                            `signInNotSetUp` for a child who has never signed in, or
     *                            `unknownReference` where the card to replace is none of the person's.
     */
    public function __invoke(AssignAccessCardRequest $request, Person $personId): AccessCard|Refusal
    {
        $card = $this->cards->assign($personId, $request->number(), $request->name(), $request->replacementFor(), $this->calling->find($request));

        return $card instanceof Refusal ? $card : AccessCard::of($card, $personId->publicId(), $this->cards->assignerOf($card));
    }
}
