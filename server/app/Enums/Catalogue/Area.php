<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

/**
 * The areas permissions are grouped by (docs/design.md PRM-1): the catalogue `x-catalogues.areas`, a map from each area
 * to its `title`, the words a screen shows over its card of permissions.
 */
enum Area: string
{
    /** People, their memberships, households and agreements (PRM-1). */
    case Members = 'members';

    /** Payments, invoices, refunds and what is owed (PRM-1). */
    case Money = 'money';

    /** The calendar, sessions and registrations (PRM-1). */
    case Events = 'events';

    /** Who is signed off on what (PRM-1). */
    case Certifications = 'certifications';

    /** Doors, tools, readers and credentials (PRM-1). */
    case Access = 'access';

    /** Notifications, mailing lists and chat accounts (PRM-1). */
    case Messages = 'messages';

    /** The reports and the exports (PRM-1). */
    case Reports = 'reports';

    /** Roles, settings, keys, plugins and the running of the system (PRM-1). */
    case System = 'system';

    /**
     * The words a screen shows for the area: the title of its card of permissions.
     */
    public function title(): string
    {
        return match ($this) {
            self::Members => 'Members',
            self::Money => 'Money',
            self::Events => 'Events',
            self::Certifications => 'Certifications',
            self::Access => 'Access',
            self::Messages => 'Messages and documents',
            self::Reports => 'Reports',
            self::System => 'System',
        };
    }
}
