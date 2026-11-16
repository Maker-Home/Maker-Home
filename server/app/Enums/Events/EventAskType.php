<?php

declare(strict_types=1);

namespace App\Enums\Events;

/**
 * What an event asks of a person who comes (docs/design.md EVT-12, AGR-4, AGE-4). Each is stated here and checked at registration.
 */
enum EventAskType: string
{
    /** It is for members alone. */
    case MembersOnly = 'membersOnly';

    /** An age band comes only with a guardian, or not at all. */
    case Age = 'age';

    /** The liability waiver, signed and current. */
    case Waiver = 'waiver';
}
