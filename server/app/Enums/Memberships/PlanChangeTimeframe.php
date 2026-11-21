<?php

declare(strict_types=1);

namespace App\Enums\Memberships;

/**
 * When a change of a membership's plan takes effect (docs/design.md PAY-40, PAY-41, PAY-44, D306).
 */
enum PlanChangeTimeframe: string
{
    /** At once: a move up or the same, and a move down an admin makes now, with the difference charged or given back then. */
    case Now = 'now';

    /** At the end of the paid term, the day after the paid-through day: a move down an admin lets the member finish the term they paid for, with nothing given back; and any change while a free month covers the present term, with nothing charged or given back. */
    case TermEnd = 'termEnd';
}
