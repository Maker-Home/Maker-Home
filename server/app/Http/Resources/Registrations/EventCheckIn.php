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
 * are current in the waiver the class asks, the parts it takes for them and who still signs it, whether they came late or left early, and the type of code
 * scanned to check them in, where one was (POR-12). A person the waiver
 * waits for has arrived and is not checked in until they sign.
 */
final readonly class EventCheckIn
{
    /**
     * @param  PublicId  $id  The check-in's id.
     * @param  PublicId  $meetingId  The meeting.
     * @param  PublicId  $eventRegistrationId  The registration.
     * @param  AttendeeSummary  $person  Who is registered.
     * @param  int  $guestCount  How many guests the registration brings.
     * @param  int  $guestsPresent  How many of those guests came, whom this check-in covers: 0 to `guestCount`, and 0 while the waiver waits.
     * @param  \DateTimeInterface  $arrivedAt  When they were marked as arrived.
     * @param  ?\DateTimeInterface  $checkedInAt  When they were checked in; null while the waiver waits.
     * @param  ?bool  $waiverCurrent  Whether they are current in the waiver now; null for a class that asks none.
     * @param  ?list<AgreementSigner>  $waiverStillToSign  Who still signs the waiver now: `person`, the person themselves, and for a person under 18 `guardian`, a parent or guardian, each until their part counts. Empty where they are current; null for a class that asks none.
     * @param  ?list<AgreementSigner>  $waiverSigners  The parts the waiver takes for the person now: `person` alone for an adult, and `person` then `guardian` for a person under 18; `waiverStillToSign` is always among them. Null for a class that asks none.
     * @param  list<CheckInToSign>  $toSign  Each document the class asks to be signed that they are not current in now, the waiver where it asks it and then each agreement its course asks, with who still signs it; empty where nothing is left. A check-in waits until it is empty.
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
