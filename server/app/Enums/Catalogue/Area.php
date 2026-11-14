<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

/**
 * The areas permissions are grouped by (docs/design.md PRM-1): the catalogue `x-catalogues.areas`.
 */
enum Area: string
{
    /** People, their memberships, households and agreements (PRM-1). */
    case Members = 'members';

    /** Payments, invoices, refunds and what is owed (PRM-1). */
    case Money = 'money';

    /** The calendar, classes and registrations (PRM-1). */
    case Events = 'events';

    /** Who is signed off on what (PRM-1). */
    case Certifications = 'certifications';

    /** Doors, devices, readers and credentials (PRM-1). */
    case Access = 'access';

    /** Notifications, mailing lists and chat accounts (PRM-1). */
    case Messages = 'messages';

    /** The reports and the exports (PRM-1). */
    case Reports = 'reports';

    /** Roles, settings, keys, providers and the running of the system (PRM-1). */
    case System = 'system';
}
