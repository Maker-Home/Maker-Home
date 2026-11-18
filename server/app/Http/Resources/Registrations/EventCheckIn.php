<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Support\PublicId;

/**
 * A registration checked in at a meeting of its class, as the roster gives it (docs/design.md EVT-9,
 * AGR-6): who, how many guests they bring, when they arrived and when they were checked in, whether they
 * are current in the waiver the class asks, and whether they came late or left early. A person the waiver
 * waits for has arrived and is not checked in until they sign.
 */
final readonly class EventCheckIn
{
    /**
     * @param  PublicId  $id  The check-in's id.
     * @param  PublicId  $meetingId  The meeting.
     * @param  PublicId  $eventRegistrationId  The registration.
     * @param  AttendeeSummary  $person  Who is registered.
     * @param  int  $guestCount  How many guests they bring, whom this check-in covers.
     * @param  \DateTimeInterface  $arrivedAt  When they were marked as arrived.
     * @param  ?\DateTimeInterface  $checkedInAt  When they were checked in; null while the waiver waits.
     * @param  ?bool  $waiverCurrent  Whether they are current in the waiver now; null for a class that asks none.
     * @param  bool  $late  Whether they came late.
     * @param  bool  $leftEarly  Whether they left before the meeting ended.
     */
    public function __construct(
        public PublicId $id,
        public PublicId $meetingId,
        public PublicId $eventRegistrationId,
        public AttendeeSummary $person,
        public int $guestCount,
        public \DateTimeInterface $arrivedAt,
        public ?\DateTimeInterface $checkedInAt,
        public ?bool $waiverCurrent,
        public bool $late,
        public bool $leftEarly,
    ) {}
}
