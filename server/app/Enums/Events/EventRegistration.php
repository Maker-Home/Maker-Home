<?php

declare(strict_types=1);

namespace App\Enums\Events;

/**
 * How a person comes to an event (docs/design.md EVT-28).
 */
enum EventRegistration: string
{
    /** A person registers here. */
    case Here = 'here';

    /** Nobody registers: a person just comes, and it is free. */
    case None = 'none';

    /** A person signs up somewhere else, as the description says; no price is stated here. */
    case Elsewhere = 'elsewhere';
}
