<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\AccessCards;

use App\Http\Requests\AccessCards\AssignAccessCardRequest;
use App\Http\Resources\AccessCards\AccessCard;
use App\Models\People\Person;
use App\Services\AccessCards\AccessCards;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Assign an access card to a person, or replace one of theirs with it (docs/design.md ACC-6, ACC-18,
 * D195, D273, NTF-9). An admin's page of a person calls it, once a reader at the desk has typed the
 * number of a blank card held to it, and so does an orientation's instructor at the end of the class. A
 * person may hold several cards, and a new one unassigns no other unless it names the one it replaces,
 * which is unassigned in the same step. A card assigned to someone else is refused in words that do not
 * say to whom, and a child on a plan who has never signed in is given none. The person is told on every
 * channel they have, and the caller is kept as the person who assigned it, or the integration key that
 * did, which an integration key given the permission may (API-22). Until the migration that keeps the key
 * has run, a key is refused as unavailable. It takes no idempotency key: a repeat for the same person answers the card as it
 * stands and does nothing twice.
 */
final readonly class AssignAccessCard
{
    /**
     * @param  AccessCards  $cards  Assigns the card.
     * @param  ActedByCaller  $actors  Who assigns it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether a card keeps the key yet.
     */
    public function __construct(
        private AccessCards $cards,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Assign it.
     *
     * @param  AssignAccessCardRequest  $request  The number, the name and the card replaced.
     * @param  Person  $personId  The person the path named.
     * @return AccessCard|Refusal A refusal with code `accessCardTaken` where the card is someone else's,
     *                            `signInNotSetUp` for a child who has never signed in, or
     *                            `unknownReference` where the card to replace is none of the person's,
     *                            or `unavailable` for a key while the update that keeps it has not run.
     */
    public function __invoke(AssignAccessCardRequest $request, Person $personId): AccessCard|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'assign access cards', ['access_cards.assigned_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $card = $this->cards->assign($personId, $request->number(), $request->name(), $request->replacementFor(), $by);

        return $card instanceof Refusal ? $card : AccessCard::of($card, $personId->publicId(), $this->cards->assignerOf($card), $this->cards->assigningKeyOf($card));
    }
}
