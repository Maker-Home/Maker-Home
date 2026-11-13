<?php

declare(strict_types=1);

namespace App\Support\System;

use App\Contracts\AuditReadAllowance;

/**
 * What a caller may see of the trail (docs/design.md AUD-7, AUD-9, PRM-11, SEC-6, SEC-10): no value kept
 * apart from any record's entries, for anyone.
 *
 * A sensitive field's values are a person's date of birth, contact details and the like, which the
 * permission function shows only through the visibility classes a caller holds for that person. Which
 * question governs reading them back out of the trail (those visibility classes for a person's record,
 * or a permission of its own) is the project lead's to decide, and the permission function is written
 * for no such question yet. Until it is, every kept-apart value is withheld: before and after read null,
 * as they do for a record the caller may not see, and holding `system.audit.view` shows the ordinary
 * fields alone.
 */
final class PermittedAuditReading implements AuditReadAllowance
{
    /**
     * Never, until the question that governs it is decided.
     *
     * @param  string  $recordKind  The kind of record.
     * @param  string  $recordPublicId  The record's public id.
     */
    #[\Override]
    public function maySeeSensitiveValues(string $recordKind, string $recordPublicId): bool
    {
        return false;
    }
}
