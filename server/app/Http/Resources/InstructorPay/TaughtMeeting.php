<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Support\PublicId;

/**
 * One meeting of a class an instructor taught, as the API gives it to them (docs/design.md INS-2, INS-7):
 * when it was scheduled, and for a class paid by the hours taught, when this instructor really started
 * and stopped it. Another instructor's times are never given.
 */
final readonly class TaughtMeeting
{
    /**
     * @param  PublicId  $meetingId  The meeting's id.
     * @param  \DateTimeInterface  $scheduledStartsAt  When it was scheduled to start.
     * @param  \DateTimeInterface  $scheduledEndsAt  When it was scheduled to end.
     * @param  ?\DateTimeInterface  $startedAt  When this instructor really started it, for a class paid by the hours taught; null where it was not recorded, and for any other class.
     * @param  ?\DateTimeInterface  $stoppedAt  When this instructor really stopped it, for a class paid by the hours taught; null where it was not recorded, and for any other class.
     */
    public function __construct(
        public PublicId $meetingId,
        public \DateTimeInterface $scheduledStartsAt,
        public \DateTimeInterface $scheduledEndsAt,
        public ?\DateTimeInterface $startedAt,
        public ?\DateTimeInterface $stoppedAt,
    ) {}
}
