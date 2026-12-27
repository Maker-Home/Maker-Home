<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;

/**
 * A session an instructor taught, as the API gives it to them (INS-1, INS-2, INS-7): a session
 * whose attendance is submitted and which kept them among its instructors, with or without a pay
 * arrangement. It counts in the calendar year its attendance was submitted, in the organization's time
 * zone, which is when its lines are worked out. It says whether it was paid by the hours taught, when it was scheduled, this instructor's
 * own times for a session paid by the hours taught, and what their lines for it come to. Each total is one amount in the
 * organization's currency, or null where there is no line to add up.
 */
#[Example(['timed' => true, 'scheduledStartsAt' => '2030-05-11T18:00:00Z', 'scheduledEndsAt' => '2030-05-11T21:00:00Z', 'startedAt' => '2030-05-11T18:04:00Z', 'stoppedAt' => '2030-05-11T21:10:00Z'])]
final readonly class TaughtSession
{
    /**
     * @param  Reference  $session  The session, by its title, its program's. It counts in the calendar year its attendance was submitted, in the organization's time zone, when its lines are worked out.
     * @param  bool  $timed  Whether its instructors were paid by the hours really taught, so their times are given.
     * @param  \DateTimeInterface  $scheduledStartsAt  When it was scheduled to start.
     * @param  \DateTimeInterface  $scheduledEndsAt  When it was scheduled to end.
     * @param  ?\DateTimeInterface  $startedAt  When this instructor really started it, for a session paid by the hours taught; null for not recorded, and for any other session. Another instructor's times are never given.
     * @param  ?\DateTimeInterface  $stoppedAt  When this instructor really stopped it, for a session paid by the hours taught; null for not recorded, and for any other session.
     * @param  Money|null  $earned  All of this instructor's lines for it, added up, or null where there is none. Derived.
     * @param  Money|null  $approved  Those of the lines the treasurer approved, paid ones among them, added up, or null where there is none. Derived.
     * @param  Money|null  $paid  Those of the lines on a payment that stands, added up, or null where there is none. Derived.
     */
    public function __construct(
        #[References('session')] public Reference $session,
        public bool $timed,
        public \DateTimeInterface $scheduledStartsAt,
        public \DateTimeInterface $scheduledEndsAt,
        public ?\DateTimeInterface $startedAt,
        public ?\DateTimeInterface $stoppedAt,
        #[Derived] public ?Money $earned,
        #[Derived] public ?Money $approved,
        #[Derived] public ?Money $paid,
    ) {}
}
