<?php

declare(strict_types=1);

namespace App\Enums\Registrations;

/**
 * What a line of the type `registration` in a person's activity says happened (docs/design.md ADM-2,
 * EVT-7, EVT-9, EVT-10, EVT-21).
 */
enum RegistrationActivity: string
{
    /** The person was registered for a class or other event. */
    case Registered = 'registered';

    /** A registration of theirs was canceled, which freed its seat. */
    case Canceled = 'canceled';

    /** They were checked in at a meeting of an event they were registered for. */
    case Attended = 'attended';

    /** They were marked as having completed a class. */
    case Completed = 'completed';

    /** They missed a class they were registered for: a no-show, as the no-show policy works it out once its attendance is submitted. */
    case Missed = 'missed';
}
