<?php

declare(strict_types=1);

namespace App\Enums\Sessions;

/**
 * How a session's waiting list gives out a seat that frees (docs/design.md EVT-31).
 */
enum WaitlistMode: string
{
    /** Each person waiting is told at once, and whoever signs up first has the seat; nothing is held. */
    case Everyone = 'everyone';

    /** The seat is offered to the next in line, and held for them for a set time. */
    case InTurn = 'inTurn';
}
