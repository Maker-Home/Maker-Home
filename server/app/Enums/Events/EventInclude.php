<?php

declare(strict_types=1);

namespace App\Enums\Events;

use App\Contracts\Includes\RecordIncludeName;

/**
 * The includes of the read of an event (docs/design.md API-25, R577, EVT-9): what a caller may ask for by name in
 * `include`, answered beside the event under `included`. Each is the first page of a list of the event's that has
 * an operation of its own, which goes on from the page's `nextCursor`.
 */
enum EventInclude: string implements RecordIncludeName
{
    /** Who is registered for the event, the first registered first, canceled ones included, fifty to a page, as listEventRegistrations lists them. */
    case Registrations = 'registrations';

    /**
     * The read of an event.
     */
    #[\Override]
    public static function read(): string
    {
        return 'readEvent';
    }
}
