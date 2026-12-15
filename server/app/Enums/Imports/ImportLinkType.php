<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * What type of local record an import link joins a source's record to (docs/design.md MIG-3, D179):
 * the types the mirror holds after phase 1, sessions, the registrations of sessions, the plans and the
 * certifications a run made from the source's plans and groups (MIG-2, CERT-12), and the programs a run made
 * from the source's sessions, each linked from its title as it is compared.
 */
enum ImportLinkType: string
{
    case Person = 'person';
    case Household = 'household';
    case Membership = 'membership';
    case Event = 'event';
    case Registration = 'registration';
    case Certification = 'certification';
    case Plan = 'plan';
    case Program = 'program';

    /**
     * The column of `import_links` that holds the local record of this type.
     */
    public function column(): string
    {
        return match ($this) {
            self::Person => 'person_id',
            self::Household => 'household_id',
            self::Membership => 'membership_id',
            self::Event => 'session_id',
            self::Registration => 'registration_id',
            self::Certification => 'certification_id',
            self::Plan => 'plan_id',
            self::Program => 'program_id',
        };
    }
}
