<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\People\PersonRecords;
use App\Contracts\People\PersonRelationships;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Http\Requests\Registrations\AcceptWaitlistOfferRequest;
use App\Http\Resources\Purchases\PurchaseStarted;
use App\Models\People\Person;
use App\Models\Registrations\EventWaitlistEntry;
use App\Services\Registrations\EventPurchases;
use App\Services\Registrations\WaitlistReader;
use App\Support\Api\AddressFacts;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\Registrations\EventPurchaseAsk;
use App\Support\Registrations\RegistrationAsk;

/**
 * Take the seat offered to a place on an event's waitlist (docs/design.md EVT-31, EVT-4): it asks a live
 * offer, and opens a purchase of seats as buying them does, for the place's person, or with the place's
 * address for one made without signing in, with no bound on free seats. The purchase holds its seats until
 * the later of the usual hold and the offer's end, and from then on all is the purchase's: what is asked to be signed, the
 * checkout and the placing. The place ends as accepted with it.
 */
final readonly class AcceptWaitlistOffer
{
    /**
     * @param  EventPurchases  $purchases  Opens the purchase.
     * @param  PersonRecords  $people  The place's person, and the other people named.
     * @param  PersonRelationships  $relationships  Whether the place's person may register each other person named: a relationship the permission to register is given through (PRM-15).
     * @param  WaitlistReader  $reader  The place's event and person.
     */
    public function __construct(
        private EventPurchases $purchases,
        private PersonRecords $people,
        private PersonRelationships $relationships,
        private WaitlistReader $reader,
    ) {}

    /**
     * Take it.
     *
     * @param  AcceptWaitlistOfferRequest  $request  Who comes.
     * @param  EventWaitlistEntry  $eventWaitlistEntryId  The place the path names.
     * @return PurchaseStarted|Refusal A refusal: `offerRanOut` where no seat is held for the place now;
     *                                 `malformed` for what a person's place sends that is on record, or what
     *                                 one made without signing in leaves out; `unknownReference` for a child
     *                                 who is not the person's; what buying seats refuses.
     */
    public function __invoke(AcceptWaitlistOfferRequest $request, EventWaitlistEntry $eventWaitlistEntryId): PurchaseStarted|Refusal
    {
        $entry = $eventWaitlistEntryId;
        $event = $this->reader->eventOf($entry);
        $buyer = $this->reader->personOf($entry);
        if ($buyer !== null) {
            $sent = array_values(array_filter(['name', 'dateOfBirth', 'children'], $request->sent(...)));
            if ($sent !== []) {
                return StandardRefusals::malformed(array_fill_keys($sent, 'This is on record already, so it is not sent.'), 'A person\'s place sends neither who they are nor children typed: they are on record.');
            }
        } elseif ($request->sent('attendeeIds')) {
            return StandardRefusals::malformed(['attendeeIds' => 'Sign in to register people on your family account.'], 'People on record are named only for a person\'s place.');
        }
        $attendees = [];
        foreach ($buyer === null ? [] : $request->attendeeIds() as $place => $attendeeId) {
            $attendee = $this->people->find($attendeeId);
            // The place's person registers whom the permission to register is given them for, read at the
            // call, as their own registration asks it (EVT-3, PRM-15).
            $theirs = $attendee !== null && $buyer !== null && $attendee->id !== $buyer->id && array_intersect(array_map(static fn (Relationship $held): string => $held->value, $this->relationships->between($buyer, $attendee)), array_map(static fn (Relationship $given): string => $given->value, Permission::EventsEventRegistrationMineCreate->builtInRelationships())) !== [];
            if (! $theirs) {
                return new Refusal(RefusalCode::UnknownReference, RegistrationAsk::ATTENDEE_NOT_YOURS, 'An id of attendeeIds names nobody the place\'s person may register.', ["attendeeIds.{$place}" => RegistrationAsk::ATTENDEE_NOT_YOURS]);
            }
            $attendees[] = $attendee;
        }
        $started = $this->purchases->start(new EventPurchaseAsk(
            $event,
            $buyer,
            $request->attends(),
            $attendees,
            $buyer === null ? $request->name() : null,
            $buyer === null ? $entry->address : null,
            $request->dateOfBirth(),
            $request->children(),
            AddressFacts::of($request)->callerAddress(),
            $request->guestCount(),
            waitlistEntry: $entry,
        ));

        return $started instanceof Refusal ? $started : PurchaseStarted::of($started);
    }
}
