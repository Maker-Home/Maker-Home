<?php

declare(strict_types=1);

namespace App\Enums\Sessions;

/**
 * How a person comes to a session (docs/design.md EVT-28).
 */
enum SessionRegistration: string
{
    /** A person registers here. */
    case Here = 'here';

    /** Nobody registers: a person just comes, and it is free. */
    case None = 'none';
}
