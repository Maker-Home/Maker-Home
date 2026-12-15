<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Support\Contract\Derived;
use App\Support\Contract\References;

/**
 * A class an instructor taught, as the API gives it to them (docs/design.md INS-1, INS-2, INS-7): a class
 * whose attendance is submitted and which kept them among its instructors, with or without a pay
 * arrangement. It counts in the calendar year its attendance was submitted, in the organization's time
 * zone, which is when its lines are worked out. It says whether it was paid by the hours taught, when it was scheduled, this instructor's
 * own times for a class paid by the hours taught, and what their lines for it come to. Each total is a list of amounts, one for each currency, empty
 * for none.
 */
final readonly class TaughtEvent
{
    /**
     * @param  Reference  $event  The class, by its title, a class's from its course. It counts in the calendar year its attendance was submitted, in the organization's time zone, when its lines are worked out.
     * @param  bool  $timed  Whether its instructors were paid by the hours really taught, so their times are given.
     * @param  \DateTimeInterface  $scheduledStartsAt  When it was scheduled to start.
     * @param  \DateTimeInterface  $scheduledEndsAt  When it was scheduled to end.
     * @param  ?\DateTimeInterface  $startedAt  When this instructor really started it, for a class paid by the hours taught; null where it was not recorded, and for any other class. Another instructor's times are never given.
     * @param  ?\DateTimeInterface  $stoppedAt  When this instructor really stopped it, for a class paid by the hours taught; null where it was not recorded, and for any other class.
     * @param  list<Money>  $earned  All of this instructor's lines for it, added up for each currency. Derived.
     * @param  list<Money>  $approved  Those of the lines the treasurer approved, paid ones among them, added up for each currency. Derived.
     * @param  list<Money>  $paid  Those of the lines on a payment that stands, added up for each currency. Derived.
     */
    public function __construct(
        #[References('event')] public Reference $event,
        public bool $timed,
        public \DateTimeInterface $scheduledStartsAt,
        public \DateTimeInterface $scheduledEndsAt,
        public ?\DateTimeInterface $startedAt,
        public ?\DateTimeInterface $stoppedAt,
        #[Derived] public array $earned,
        #[Derived] public array $approved,
        #[Derived] public array $paid,
    ) {}
}
