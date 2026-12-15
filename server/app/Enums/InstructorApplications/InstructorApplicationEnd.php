<?php

declare(strict_types=1);

namespace App\Enums\InstructorApplications;

/**
 * How an instructor application ended (docs/design.md EVT-41), kept once when it ends.
 */
enum InstructorApplicationEnd: string
{
    /** An admin who manages events accepted it: the person was certified to teach the program. */
    case Accepted = 'accepted';

    /** An admin declined it, with a reason the person was told. */
    case Declined = 'declined';

    /** The person withdrew it. */
    case Withdrawn = 'withdrawn';
}
