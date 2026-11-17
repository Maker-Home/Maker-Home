<?php

declare(strict_types=1);

namespace App\Enums\Queues;

/**
 * A type of thing a person whose membership lapsed or ended may still hold (docs/design.md MEM-19): what
 * an item of the Leaving queue counts. Each part that keeps such things reports its own type.
 */
enum HeldType: string
{
    // The services part.

    /** A unit of an extra service, such as a storage shelf, not yet found empty (SVC-6). */
    case Unit = 'unit';

    // The registrations part.

    /** A registration for an event that has not ended. */
    case Registration = 'registration';

    // The printed codes part.

    /** A printed code that is not revoked. */
    case PrintedCode = 'printedCode';

    // The badges part.

    /** A phone with the person's badge that is not revoked. */
    case Phone = 'phone';
}
