<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

/**
 * The layouts a type of hardware may state it draws (docs/design.md HW-9, HW-14): the catalogue
 * `x-catalogues.hardwareLayouts`. A layout is a named arrangement of a screen, and each one names the
 * permissions it needs. A piece of a type that states its layouts shows one of them, or nothing, as its
 * screen, and its key holds the permissions of the one set beside its type's own, read at each call.
 */
enum HardwareLayout: string
{
    /** Who is in the building (HW-10). */
    case WhosHere = 'whosHere';

    /** The sessions of the next two weeks, as a visitor sees them (EVT-2). */
    case UpcomingSessions = 'upcomingSessions';

    /** Who is in the building and the sessions of the next two weeks, side by side on one screen (HW-14). */
    case WhosHereAndUpcomingSessions = 'whosHereAndUpcomingSessions';

    /** The entrance station's Sign an agreement, drawn by the frontend for hardware that is a browser (HW-12, HW-14). */
    case SignAgreement = 'signAgreement';

    /**
     * The permissions a key holds while its hardware shows this layout, beside its type's own.
     *
     * @return list<Permission>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::WhosHere, self::WhosHereAndUpcomingSessions => [Permission::AccessPresenceView],
            self::UpcomingSessions => [],
            self::SignAgreement => [Permission::EventsSignatureRequestCreate],
        };
    }
}
