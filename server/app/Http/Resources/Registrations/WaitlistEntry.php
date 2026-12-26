<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\Registrations\WaitlistEntryState;
use App\Enums\Registrations\WaitlistPurchaseState;
use App\Http\Resources\Reference;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A place on a session's waitlist, as the API gives it (EVT-31): the session, the seats it asks
 * and where it stands; to a caller who may read places on waitlists, its person, its place in line, its
 * offer and its moments; and to one who may list who is registered, the address of a place made without
 * signing in and how many offers it let run out; and for a place that took its seat by a purchase, where
 * that purchase stands. A caller nobody signed in who has just joined is given the first five fields alone.
 * Its state, its place in line and its purchase's state are worked out when asked.
 */
#[Example(['id' => 'Bs5kD8tL', 'quantity' => 1, 'state' => 'waiting', 'position' => 2, 'offerShared' => false, 'createdAt' => '2030-01-15T14:05:00Z', 'offersMissed' => 0])]
final readonly class WaitlistEntry
{
    /**
     * @param  PublicId  $id  The place's id.
     * @param  Reference  $session  The session.
     * @param  int  $quantity  The seats wanted, 1 to 9.
     * @param  WaitlistEntryState  $state  Where it stands, by the first that fits: accepted or left, as it ended; closed, where the session has stopped taking registrations; offered, while its offer's time is ahead; waiting.
     * @param  ?Reference  $person  Whose it is; left out for one made without signing in, and to a caller given the first fields alone.
     * @param  ?int  $position  Its place among the places waiting or offered, by joining; left out for one ended.
     * @param  ?\DateTimeInterface  $offerExpiresAt  Until when a seat is held for it; left out where none is offered.
     * @param  ?bool  $offerShared  Whether the seat offered goes to the first of everyone waiting who takes it.
     * @param  ?\DateTimeInterface  $createdAt  When it was made, which sets its place in line.
     * @param  ?\DateTimeInterface  $endedAt  When it ended; left out while it stands.
     * @param  ?string  $email  The address of a place made without signing in, for a caller who may list who is registered; left out otherwise.
     * @param  ?int  $offersMissed  How many offers it let run out, for a caller who may list who is registered; left out otherwise.
     * @param  ?WaitlistPurchaseState  $purchaseState  Where the purchase it opened to take its seat stands: open, paid, or ended without the seat; given only for a place accepted by a purchase, and left out otherwise.
     * @param  ?Reference  $pricingLevel  The pricing level it waits for, where its session limits its seats by its levels, so its place is its place in that level's list and a seat it is offered is of that level (EVT-31); left out for a place on the session's one list.
     */
    public function __construct(
        public PublicId $id,
        #[References('session')] public Reference $session,
        public int $quantity,
        #[Derived] public WaitlistEntryState $state,
        #[MayBeLeftOut] #[References('person')] public ?Reference $person = null,
        #[MayBeLeftOut] #[Derived] public ?int $position = null,
        #[MayBeLeftOut] #[Derived] public ?\DateTimeInterface $offerExpiresAt = null,
        #[MayBeLeftOut] #[Derived] public ?bool $offerShared = null,
        #[MayBeLeftOut] public ?\DateTimeInterface $createdAt = null,
        #[MayBeLeftOut] public ?\DateTimeInterface $endedAt = null,
        #[MayBeLeftOut] public ?string $email = null,
        #[MayBeLeftOut] #[Derived] public ?int $offersMissed = null,
        #[MayBeLeftOut] #[Derived] public ?WaitlistPurchaseState $purchaseState = null,
        #[MayBeLeftOut] #[References('pricingLevel')] public ?Reference $pricingLevel = null,
    ) {}
}
