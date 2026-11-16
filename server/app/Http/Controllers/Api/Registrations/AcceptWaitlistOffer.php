<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\People\Guardianships;
use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\RefusalCode;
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

/**
 * Take the seat offered to a place on an event's waitlist (docs/design.md EVT-31, EVT-4): it asks a live
 * offer, and opens a purchase of seats as buying them does, for the place's person, or with the place's
 * address for one made without signing in, with no bound on free seats. The purchase holds its seats until
 * the later of the usual hold and the offer's end, and from then on all is the purchase's: the waiver, the
 * checkout and the placing. The place ends as accepted with it.
 */
final readonly class AcceptWaitlistOffer
{
    /**
     * @param  EventPurchases  $purchases  Opens the purchase.
     * @param  PersonRecords  $people  The place's person, and their children.
     * @param  Guardianships  $guardians  Whether each child named is the person's.
     * @param  WaitlistReader  $reader  The place's event and person.
     */
    public function __construct(
        private EventPurchases $purchases,
        private PersonRecords $people,
        private Guardianships $guardians,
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
            $sent = array_values(array_filter(['name', 'dateOfBirth', 'emergencyContact', 'children'], $request->sent(...)));
            if ($sent !== []) {
                return StandardRefusals::malformed(array_fill_keys($sent, 'This is on record already, so it is not sent.'), 'A person\'s place sends neither who they are nor children typed: they are on record.');
            }
        } elseif ($request->sent('childIds')) {
            return StandardRefusals::malformed(['childIds' => 'Sign in to register children on record.'], 'Children on record are named only for a person\'s place.');
        }
        $children = [];
        foreach ($buyer === null ? [] : $request->childIds() as $place => $childId) {
            $child = $this->people->find($childId);
            $theirs = $child !== null && $child->id !== $buyer?->id && in_array($buyer?->id, array_map(static fn (Person $guardian): int => $guardian->id, $this->guardians->guardiansOf($child)), true);
            if (! $theirs) {
                return new Refusal(RefusalCode::UnknownReference, 'That child is not one you can register.', 'A child names a person the place\'s person is not the guardian of.', ["childIds.{$place}" => 'Not a child you can register.']);
            }
            $children[] = $child;
        }
        $started = $this->purchases->start(new EventPurchaseAsk(
            $event,
            $buyer,
            $request->attends(),
            $children,
            $buyer === null ? $request->name() : null,
            $buyer === null ? $entry->address : null,
            $request->dateOfBirth(),
            $request->emergencyContact(),
            $request->children(),
            AddressFacts::of($request)->callerAddress(),
            $request->guestCount(),
            waitlistEntry: $entry,
        ));

        return $started instanceof Refusal ? $started : PurchaseStarted::of($started);
    }
}
