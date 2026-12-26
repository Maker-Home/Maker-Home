<?php

declare(strict_types=1);

namespace App\Http\Resources\TimeEntries;

use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * When one instructor of a session was to start and end it, and when they really started and stopped it
 * (INS-1, INS-2, POR-12). It has no id of its own: its session and its instructor name it. A time that is null is not recorded, and the scheduled time then stands for it.
 */
#[Example(['sessionId' => 'Fy7nG3wR', 'scheduledStartsAt' => '2030-05-11T18:00:00Z', 'scheduledEndsAt' => '2030-05-11T21:00:00Z', 'startedAt' => '2030-05-11T18:04:00Z', 'stoppedAt' => '2030-05-11T21:10:00Z'])]
final readonly class TimeEntry
{
    /**
     * @param  PublicId  $sessionId  The session.
     * @param  Reference  $instructor  Who taught it.
     * @param  \DateTimeInterface  $scheduledStartsAt  The session's scheduled start.
     * @param  \DateTimeInterface  $scheduledEndsAt  The session's scheduled end.
     * @param  ?\DateTimeInterface  $startedAt  When they started, by Start session or a correction; null for not recorded, where the scheduled start stands.
     * @param  ?\DateTimeInterface  $stoppedAt  When they stopped, by End session, by the submitting of the session's attendance, or by a correction; null for not recorded, where the scheduled end stands.
     * @param  ?TimeEntryCorrection  $correction  The last correction of the times; null where none was made.
     */
    public function __construct(
        public PublicId $sessionId,
        #[References('person')] public Reference $instructor,
        public \DateTimeInterface $scheduledStartsAt,
        public \DateTimeInterface $scheduledEndsAt,
        public ?\DateTimeInterface $startedAt,
        public ?\DateTimeInterface $stoppedAt,
        public ?TimeEntryCorrection $correction,
    ) {}
}
