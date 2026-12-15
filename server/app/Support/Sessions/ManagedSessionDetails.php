<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Enums\Sessions\SessionState;
use App\Http\Resources\InstructorPay\SessionPayArrangement;
use App\Http\Resources\SessionListings\SessionListing;
use App\Http\Resources\Sessions\SessionAccess;
use App\Http\Resources\Sessions\SessionRangeCounts;
use App\Http\Resources\Sessions\SessionRecurrence;
use App\Support\PublicId;

/**
 * The facts of one session that the admins who run sessions are told beside what the calendar answers
 * (docs/design.md ADM-1, EVT-26, EVT-29, INS-3, PAY-67), built for a page of sessions at once and written into
 * the session's one answer for a caller who reads every session. Which of them leaves for which caller is the
 * answer's to say.
 */
final readonly class ManagedSessionDetails
{
    /**
     * @param  SessionState  $state  Where it stands, worked out from its moments.
     * @param  bool  $private  Whether it is a private use of an area, canceled or not.
     * @param  ?string  $onlineLink  The link of an online session; null for any other.
     * @param  ?\DateTimeInterface  $recordedAt  When a class recorded what it ran at from its program; null while it follows its program.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  ?\DateTimeInterface  $publishedAt  When it was published; null for none.
     * @param  ?PublicId  $firstOfRunId  The first session of its run, for a repeat; null for any other.
     * @param  ?string  $runEndsOn  The day its run's last session that is not canceled starts, `Y-m-d`; null for a session of no run.
     * @param  ?SessionRecurrence  $recurrence  How its run recurs, as its first session keeps it; null for a session of no run, or of a run made before its rule was kept.
     * @param  SessionAccess  $access  What its registrations let their holders into.
     * @param  bool  $waitlistModeOwn  Whether it states how its waiting list works itself.
     * @param  list<PublicId>  $instructorsNotCertified  Its instructors not certified to teach it now.
     * @param  ?bool  $mayTakeAttendance  Whether the caller may take its attendance now; null for a caller who may not read its roster.
     * @param  ?bool  $maySubmitAttendance  Whether the caller may submit its attendance now; null for a caller who may not read its roster.
     * @param  ?SessionPayArrangement  $payArrangement  How its instructors are paid; null for none.
     * @param  ?list<SessionListing>  $listings  Where it is posted; null for a row of a list, which is built without it.
     * @param  ?SessionRangeCounts  $ranges  What a cancel or a move would change for each of the three choices; null for a row of a list, which is built without it.
     */
    public function __construct(
        public SessionState $state,
        public bool $private,
        public ?string $onlineLink,
        public ?\DateTimeInterface $recordedAt,
        public \DateTimeInterface $createdAt,
        public ?\DateTimeInterface $publishedAt,
        public ?PublicId $firstOfRunId,
        public ?string $runEndsOn,
        public ?SessionRecurrence $recurrence,
        public SessionAccess $access,
        public bool $waitlistModeOwn,
        public array $instructorsNotCertified,
        public ?bool $mayTakeAttendance,
        public ?bool $maySubmitAttendance,
        public ?SessionPayArrangement $payArrangement,
        public ?array $listings,
        public ?SessionRangeCounts $ranges = null,
    ) {}
}
