<?php

declare(strict_types=1);

namespace App\Http\Resources\TimeEntries;

use App\Http\Resources\Reference;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * When one instructor of a class was to start and end one meeting, and when they really started and
 * stopped it (docs/design.md INS-1, INS-2, POR-12). It has no id of its own: its meeting and its instructor
 * name it. A time that is null is not recorded, and the scheduled time then stands for it.
 */
final readonly class TimeEntry
{
    /**
     * @param  PublicId  $eventId  The class.
     * @param  PublicId  $meetingId  The meeting.
     * @param  Reference  $instructor  Who taught it.
     * @param  \DateTimeInterface  $scheduledStartsAt  The meeting's scheduled start.
     * @param  \DateTimeInterface  $scheduledEndsAt  The meeting's scheduled end.
     * @param  ?\DateTimeInterface  $startedAt  When they started, by Start class or a correction; null for not recorded, where the scheduled start stands.
     * @param  ?\DateTimeInterface  $stoppedAt  When they stopped, as the class's attendance was submitted, or by a correction; null for not recorded, where the scheduled end stands.
     * @param  ?TimeEntryCorrection  $correction  The last correction of the times; null where none was made.
     */
    public function __construct(
        public PublicId $eventId,
        public PublicId $meetingId,
        #[References('person')] public Reference $instructor,
        public \DateTimeInterface $scheduledStartsAt,
        public \DateTimeInterface $scheduledEndsAt,
        public ?\DateTimeInterface $startedAt,
        public ?\DateTimeInterface $stoppedAt,
        public ?TimeEntryCorrection $correction,
    ) {}
}
