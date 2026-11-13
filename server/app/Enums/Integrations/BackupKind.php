<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * What a backup holds (docs/design.md OPS-3, AUD-6).
 */
enum BackupKind: string
{
    /** The database. */
    case Database = 'database';

    /** The copy of the audit trail. */
    case AuditTrail = 'auditTrail';
}
