<?php

declare(strict_types=1);

namespace App\Enums\Sessions;

/**
 * Which of a session's prices the caller would pay today (docs/design.md EVT-2, EVT-5).
 */
enum SessionPriceFor: string
{
    /** The member's price: the caller is a member in good standing or in grace. */
    case Member = 'member';

    /** The nonmember's price. */
    case Nonmember = 'nonmember';
}
