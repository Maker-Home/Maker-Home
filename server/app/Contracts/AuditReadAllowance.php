<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * What one caller may see of the trail, as the permission answer gives it (docs/design.md PRM-11, AUD-7,
 * AUD-9). The audit reader is handed one with every read and decides nothing about permission itself.
 *
 * An entry's ordinary values are shown to anyone the operation lets read the trail; a secret field's
 * values never exist to show. What varies by caller and by record is a sensitive field's kept-apart
 * values.
 */
interface AuditReadAllowance
{
    /**
     * Whether the caller may see the kept-apart values of one record's entries.
     *
     * @param  string  $recordKind  The kind of record.
     * @param  string  $recordPublicId  The record's public id.
     */
    public function maySeeSensitiveValues(string $recordKind, string $recordPublicId): bool;
}
