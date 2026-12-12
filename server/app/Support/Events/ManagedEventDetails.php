<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Enums\Events\EventState;
use App\Http\Resources\EventListings\EventListing;
use App\Http\Resources\Events\EventAccess;
use App\Http\Resources\Events\EventRangeCounts;
use App\Http\Resources\Events\EventRecurrence;
use App\Http\Resources\InstructorPay\EventPayArrangement;
use App\Http\Resources\Pricing\LineTypeTaxClass;
use App\Support\PublicId;

/**
 * The facts of one event that the admins who run events are told beside what the calendar answers
 * (docs/design.md ADM-1, EVT-26, EVT-29, INS-3, PAY-67), built for a page of events at once and written into
 * the event's one answer for a caller who reads every event. Which of them leaves for which caller is the
 * answer's to say.
 */
final readonly class ManagedEventDetails
{
    /**
     * @param  EventState  $state  Where it stands, worked out from its moments.
     * @param  bool  $private  Whether it is a private use of an area, canceled or not.
     * @param  ?string  $onlineLink  The link of an online event; null for any other.
     * @param  ?int  $lengthSeconds  How long a meeting of it lasts where its end is not given; null for none.
     * @param  ?\DateTimeInterface  $recordedAt  When a class recorded what it ran at from its course; null while it follows its course.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  ?\DateTimeInterface  $publishedAt  When it was published; null for none.
     * @param  ?PublicId  $firstOfRunId  The first event of its run, for a repeat; null for any other.
     * @param  ?string  $runEndsOn  The day its run's last event that is not canceled starts, `Y-m-d`; null for an event of no run.
     * @param  ?EventRecurrence  $recurrence  How its run recurs, as its first event keeps it; null for an event of no run, or of a run made before its rule was kept.
     * @param  EventAccess  $access  What its registrations let their holders into.
     * @param  bool  $waitlistModeOwn  Whether it states how its waiting list works itself.
     * @param  list<PublicId>  $instructorsNotCertified  Its instructors not certified to teach it now.
     * @param  ?bool  $mayTakeAttendance  Whether the caller may take its attendance now; null for a caller who may not read its roster.
     * @param  ?bool  $maySubmitAttendance  Whether the caller may submit its attendance now; null for a caller who may not read its roster.
     * @param  ?EventPayArrangement  $payArrangement  How its instructors are paid; null for none.
     * @param  ?list<EventListing>  $listings  Where it is posted; null for a row of a list, which is built without it.
     * @param  ?list<LineTypeTaxClass>  $taxClasses  The lines of a general event set apart in a tax class of their own; null for a class.
     * @param  ?EventRangeCounts  $ranges  What a cancel or a move would change for each of the three choices; null for a row of a list, which is built without it.
     */
    public function __construct(
        public EventState $state,
        public bool $private,
        public ?string $onlineLink,
        public ?int $lengthSeconds,
        public ?\DateTimeInterface $recordedAt,
        public \DateTimeInterface $createdAt,
        public ?\DateTimeInterface $publishedAt,
        public ?PublicId $firstOfRunId,
        public ?string $runEndsOn,
        public ?EventRecurrence $recurrence,
        public EventAccess $access,
        public bool $waitlistModeOwn,
        public array $instructorsNotCertified,
        public ?bool $mayTakeAttendance,
        public ?bool $maySubmitAttendance,
        public ?EventPayArrangement $payArrangement,
        public ?array $listings,
        public ?array $taxClasses,
        public ?EventRangeCounts $ranges = null,
    ) {}
}
