<?php

declare(strict_types=1);

namespace App\Enums\Registrations;

use App\Contracts\Includes\RecordIncludeName;

/**
 * The includes of a registration's read (docs/design.md API-25, EVT-46): what a caller may ask for by name in
 * `include`, answered beside the registration under `included`. Each is the first page of a list that has an
 * operation of its own, which goes on from the page's `nextCursor`.
 */
enum RegistrationInclude: string implements RecordIncludeName
{
    /** The messages about the registration, newest first, 10 to a page, as listEventRegistrationMessages lists them. */
    case Messages = 'messages';

    /**
     * The registration's read.
     */
    #[\Override]
    public static function read(): string
    {
        return 'readEventRegistration';
    }
}
