<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The group of the admin screens a setting is listed under (docs/design.md OPS-16), one of the groups the
 * admin menu draws. The part that declares a setting names its group where it declares it.
 */
enum SettingGroup: string
{
    /** Doors, tools, certifications and who may enter. */
    case Access = 'access';

    /** Messages, notifications, broadcasts and the transports that carry them. */
    case Communications = 'communications';

    /** Payments, billing, invoices and the ledger. */
    case Financials = 'financials';

    /** Programs, sessions, registrations and reviews. */
    case Programs = 'programs';

    /** Reports, the audit trail and violations. */
    case Reports = 'reports';

    /** How the organization runs: its name and words, plans, people, the store and hardware. */
    case OpsSettings = 'opsSettings';

    /** How the system runs: sign-in, security, limits, logs, backups, files and plugins. */
    case SysSettings = 'sysSettings';
}
