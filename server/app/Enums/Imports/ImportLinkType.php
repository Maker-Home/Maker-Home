<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * What type of local record an import link joins a source's record to (MIG-3, MIG-6): people, households
 * and memberships, sessions and their registrations, the plans and the certifications a run made from the
 * source's plans and groups (MIG-2, CERT-12), and the programs a run made from the source's sessions, each
 * linked from its title as it is compared.
 */
enum ImportLinkType: string
{
    /** A person's record. */
    case Person = 'person';

    /** A household, which the source calls a bundle or a group. */
    case Household = 'household';

    /** A membership. */
    case Membership = 'membership';

    /** A session, which the source calls an event. */
    case Event = 'event';

    /** A registration for a session. */
    case Registration = 'registration';

    /** A certification a run made from the source's plans and groups (CERT-12). */
    case Certification = 'certification';

    /** A plan a run made from the source's plans. */
    case Plan = 'plan';

    /** A program a run made from the source's sessions, linked from its title. */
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
