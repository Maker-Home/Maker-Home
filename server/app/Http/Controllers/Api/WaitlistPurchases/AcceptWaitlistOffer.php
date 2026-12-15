<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\WaitlistPurchases;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Http\Middleware\ResolveInputIds;
use App\Http\Requests\WaitlistPurchases\AcceptWaitlistOfferRequest;
use App\Http\Resources\Purchases\PurchaseStarted;
use App\Models\People\Person;
use App\Models\Registrations\SessionWaitlistEntry;
use App\Services\Registrations\SessionPurchases;
use App\Services\Registrations\WaitlistReader;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Api\InputRecords;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use App\Support\Registrations\SessionPurchaseAsk;

/**
 * Take the seat offered to a place on a session's waitlist (docs/design.md EVT-31, EVT-4): it asks a live
 * offer, and opens a purchase of seats as buying them does, for the place's person, or with the place's
 * address for one made without signing in, with no bound on free seats. The purchase holds its seats until
 * the later of the usual hold and the offer's end, and from then on all is the purchase's: what is asked to be signed, the
 * checkout and the placing. The place ends as accepted with it.
 */
final readonly class AcceptWaitlistOffer
{
    /**
     * @param  SessionPurchases  $purchases  Opens the purchase.
     * @param  Authorizer  $permissions  Whether the caller may register each other person named, by their own credential (PRM-15).
     * @param  WaitlistReader  $reader  The place's session and person.
     */
    public function __construct(
        private SessionPurchases $purchases,
        private Authorizer $permissions,
        private WaitlistReader $reader,
    ) {}

    /**
     * Take it.
     *
     * @param  AcceptWaitlistOfferRequest  $request  Who comes.
     * @param  SessionWaitlistEntry  $sessionWaitlistEntryId  The place the path names.
     * @return PurchaseStarted|Refusal A refusal: `offerRanOut` where no seat is held for the place now;
     *                                 `invalidArgument` for what a person's place sends that is on record, or what
     *                                 one made without signing in leaves out; `unknownReference` for a person
     *                                 the caller may not register; what buying seats refuses.
     */
    public function __invoke(AcceptWaitlistOfferRequest $request, SessionWaitlistEntry $sessionWaitlistEntryId): PurchaseStarted|Refusal
    {
        $entry = $sessionWaitlistEntryId;
        $session = $this->reader->sessionOf($entry);
        $buyer = $this->reader->personOf($entry);
        if ($buyer !== null) {
            $sent = array_values(array_filter(['name', 'dateOfBirth', 'children'], $request->sent(...)));
            if ($sent !== []) {
                return StandardRefusals::invalidArgument(array_fill_keys($sent, 'This is on record already, so it is not sent.'), 'A person\'s place sends neither who they are nor children typed: they are on record.');
            }
        } elseif ($request->sent('attendeeIds')) {
            return StandardRefusals::invalidArgument(['attendeeIds' => 'Sign in to register people on your family account.'], 'People on record are named only for a person\'s place.');
        }
        $caller = Caller::of($request);
        $attendees = [];
        foreach (array_keys($buyer === null ? [] : $request->attendeeIds()) as $place) {
            $attendee = InputRecords::of($request)->one("attendeeIds.{$place}", Person::class);
            // Whom the offer seats besides its person is decided by the caller's own credential, as their own
            // registration asks it (EVT-3, PRM-15), never by the place's person's relationships: the token of
            // the emailed link reaches its one place, so it seats the place's person alone.
            $theirs = $attendee !== null && $buyer !== null && $attendee->id !== $buyer->id && $this->permissions->checkRecord($caller, Permission::EventsRegistrationMineCreate, $attendee) === true;
            if (! $theirs) {
                return ResolveInputIds::unknown("attendeeIds.{$place}");
            }
            $attendees[] = $attendee;
        }
        $started = $this->purchases->start(new SessionPurchaseAsk(
            $session,
            $buyer,
            $request->attends(),
            $attendees,
            $buyer === null ? $request->name() : null,
            $buyer === null ? $entry->address : null,
            $request->dateOfBirth(),
            $request->children(),
            AddressDetails::of($request)->callerAddress(),
            $request->guestCount(),
            waitlistEntry: $entry,
            pricingLevelIds: $request->pricingLevelIds(),
        ));

        return $started instanceof Refusal ? $started : PurchaseStarted::of($started);
    }
}
