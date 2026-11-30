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
 * zone, which is when its lines are worked out. It says whether it was paid by the hours taught, its meetings with this instructor's own
 * times, and what their lines for it come to. Each total is a list of amounts, one for each currency, empty
 * for none.
 */
final readonly class TaughtEvent
{
    /**
     * @param  Reference  $event  The class, by its title, a class's from its course. It counts in the calendar year its attendance was submitted, in the organization's time zone, when its lines are worked out.
     * @param  bool  $timed  Whether its instructors were paid by the hours really taught, so their times are given.
     * @param  list<TaughtMeeting>  $meetings  Its meetings, the earliest first.
     * @param  list<Money>  $earned  All of this instructor's lines for it, added up for each currency. Derived.
     * @param  list<Money>  $approved  Those of the lines the treasurer approved, paid ones among them, added up for each currency. Derived.
     * @param  list<Money>  $paid  Those of the lines on a payment that stands, added up for each currency. Derived.
     */
    public function __construct(
        #[References('event')] public Reference $event,
        public bool $timed,
        public array $meetings,
        #[Derived] public array $earned,
        #[Derived] public array $approved,
        #[Derived] public array $paid,
    ) {}
}
