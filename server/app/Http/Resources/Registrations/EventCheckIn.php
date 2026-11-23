<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\Access\AccessCredentialType;
use App\Enums\Agreements\AgreementSigner;
use App\Support\Contract\Derived;
use App\Support\PublicId;

/**
 * A registration checked in at a meeting of its class, as the roster gives it (docs/design.md EVT-9,
 * AGR-6): who, how many guests they bring and how many of those came, when they arrived and when they were checked in, whether they
 * have still to sign anything the class asks, with who still signs each, whether they came late or left early, and the type of code
 * scanned to check them in, where one was (POR-12). A person who waits to
 * sign has arrived and is not checked in until they are current in everything the class asks.
 */
final readonly class EventCheckIn
{
    /**
     * @param  PublicId  $id  The check-in's id.
     * @param  PublicId  $meetingId  The meeting.
     * @param  PublicId  $eventRegistrationId  The registration.
     * @param  AttendeeSummary  $person  Who is registered.
     * @param  int  $guestCount  How many guests the registration brings.
     * @param  int  $guestsPresent  How many of those guests came, whom this check-in covers: 0 to `guestCount`, and 0 while it waits to sign.
     * @param  \DateTimeInterface  $arrivedAt  When they were marked as arrived.
     * @param  ?\DateTimeInterface  $checkedInAt  When they were checked in; null while it waits to sign.
     * @param  ?bool  $waiverCurrent  Whether nothing is left for them to sign: `toSign` is empty. Null for a class that asks nothing to be signed. It goes once the screens read `toSign`.
     * @param  ?list<AgreementSigner>  $waiverStillToSign  Who still signs the first document of `toSign`: `person`, the person themselves, and for a person under 18 `guardian`, a parent or guardian, each until their part counts. Empty where nothing is left; null for a class that asks nothing to be signed. It goes once the screens read `toSign`.
     * @param  ?list<AgreementSigner>  $waiverSigners  The parts the first document of `toSign` takes for the person now: `person` alone for an adult, and `person` then `guardian` for a person under 18; `waiverStillToSign` is always among them. Where nothing is left, the parts a document takes for them. Null for a class that asks nothing to be signed. It goes once the screens read `toSign`.
     * @param  list<CheckInToSign>  $toSign  Each document the class asks to be signed that they are not current in now, with who still signs it, in order: where the class asks what its place requires, the agreements its area and each area above list, nearest first (held elsewhere, what the areas at the top list; online, none); then each its course asks; empty where nothing is left. A check-in waits until it is empty.
     * @param  bool  $late  Whether they came late.
     * @param  bool  $leftEarly  Whether they left before the meeting ended.
     * @param  ?AccessCredentialType  $credentialType  The type of code scanned to check them in; null where they were checked in by a tap on their name.
     */
    public function __construct(
        public PublicId $id,
        public PublicId $meetingId,
        public PublicId $eventRegistrationId,
        public AttendeeSummary $person,
        public int $guestCount,
        public int $guestsPresent,
        public \DateTimeInterface $arrivedAt,
        public ?\DateTimeInterface $checkedInAt,
        #[Derived] public ?bool $waiverCurrent,
        #[Derived] public ?array $waiverStillToSign,
        #[Derived] public ?array $waiverSigners,
        #[Derived] public array $toSign,
        public bool $late,
        public bool $leftEarly,
        public ?AccessCredentialType $credentialType,
    ) {}
}
