<?php

declare(strict_types=1);

namespace App\Enums\Events;

/**
 * Which of an event's prices the caller would pay today (docs/design.md EVT-2, EVT-5).
 */
enum EventPriceFor: string
{
    /** The member's price: the caller is a member in good standing or in grace. */
    case Member = 'member';

    /** The nonmember's price. */
    case Nonmember = 'nonmember';
}
