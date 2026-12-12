<?php

declare(strict_types=1);

namespace App\Listeners\SignInPages;

use App\Contracts\Hooks\HookListener;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\HookName;
use App\Services\SignInPages\LinkLandings;
use App\Services\SignInPages\LinkMessages;
use App\Support\FirstParty\FirstPartyLanding;
use App\Support\Hooks\HookAnnouncement;

/**
 * Sends the link that confirms an address a person's messages go to, once it is typed here (docs/design.md
 * SEC-14, NTF-7, R80): the sign-in pages' listener on `person.created` and `person.updated` where the
 * email changed. Until it is confirmed, a notice to that address is held to the day's cap and leaves out
 * what the person typed. A sign-in address is the person's already, and an address an import brought
 * counts as confirmed and is announced by no hook (MIG-22), so neither is sent a link. The address is read
 * from the record when the listener runs, never from the hook, and one confirmed or changed meanwhile
 * gets none. Nothing is sent to an address another person signs in with, nor past the day's number of
 * such links for one person ({@see LinkMessages::sendMessageAddress()}), the hook's id naming the ask.
 * Run twice for one hook it is one ask and sends a second link, which works as the first. The link lands
 * on the first-party frontend whose call typed the address, as the hook kept it, else on the frontend on
 * file (API-13).
 */
final readonly class ConfirmTypedMessageAddress implements HookListener
{
    /** The hooks it listens on. */
    public const array HOOKS = [HookName::PersonCreated, HookName::PersonUpdated];

    /** The changed field it acts on, as the API names it. */
    private const string EMAIL = 'email';

    /**
     * @param  PersonRepository  $people  Finds the person.
     * @param  LinkMessages  $messages  Makes and sends the link.
     * @param  LinkLandings  $landings  Where it lands.
     * @param  FirstPartyLanding  $landing  The frontend the hook's call came through.
     */
    public function __construct(
        private PersonRepository $people,
        private LinkMessages $messages,
        private LinkLandings $landings,
        private FirstPartyLanding $landing,
    ) {}

    /**
     * Send the link, where the email changed to an address not yet confirmed.
     *
     * @param  HookAnnouncement  $hook  The hook: its `personId` and the fields that changed.
     */
    #[\Override]
    public function handle(HookAnnouncement $hook): void
    {
        $personId = $hook->ids['personId'] ?? null;
        if (! in_array(self::EMAIL, $hook->changedFields, true) || $personId === null) {
            return;
        }
        $person = $this->people->find($personId);
        if ($person !== null) {
            $this->messages->sendMessageAddressWhileUnconfirmed($person, $hook->hookId->value, $this->landings->landing($this->landing->through($hook->frontendKeyId, $hook->frontendOrigin)));
        }
    }
}
