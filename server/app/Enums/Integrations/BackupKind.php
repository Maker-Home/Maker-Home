<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * What a backup holds (docs/design.md OPS-3, AUD-6, SEC-17).
 */
enum BackupKind: string
{
    /** The database. */
    case Database = 'database';

    /** The copy of the audit trail. */
    case AuditTrail = 'auditTrail';

    /** The stored files the database records, each as its storage provider keeps it. */
    case StoredFiles = 'storedFiles';

    /**
     * What it holds, in words.
     */
    public function words(): string
    {
        return match ($this) {
            self::Database => 'database',
            self::AuditTrail => 'audit trail',
            self::StoredFiles => 'stored files',
        };
    }
}
