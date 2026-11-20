<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * What type of local record an import link joins a source's record to (docs/design.md MIG-3, D179):
 * the types the mirror holds after phase 1, plans aside, which the treasurer enters by hand, events, and
 * the registrations of events.
 */
enum ImportLinkType: string
{
    case Person = 'person';
    case Household = 'household';
    case Membership = 'membership';
    case Event = 'event';
    case Registration = 'registration';

    /**
     * The column of `import_links` that holds the local record of this type.
     */
    public function column(): string
    {
        return match ($this) {
            self::Person => 'person_id',
            self::Household => 'household_id',
            self::Membership => 'membership_id',
            self::Event => 'event_id',
            self::Registration => 'event_registration_id',
        };
    }
}
