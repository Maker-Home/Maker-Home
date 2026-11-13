<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Support\Audit\AuditReference;

/**
 * A record: an Eloquent model that is written only through the audit path (docs/design.md AUD-1).
 *
 * A record model implements this and uses the traits {@see Audited} and
 * {@see HasPublicId}, which give it everything here but its audit classes.
 */
interface AuditedRecord
{
    /**
     * The audit class of every column of the model's table but its row key (AUD-9), declared once, on the
     * model. A column without one is refused at the save, and a test fails for it.
     *
     * @return array<string, AuditClass> Column name to its class.
     */
    public static function auditClasses(): array;

    /**
     * What each column that refers to another row refers to (SEC-10): every column named `<thing>_id`
     * but `public_id`, and every column of a foreign key. One without a declaration is refused at the
     * save, and a test fails for it. The entry holds the referred record's public id, or no value.
     *
     * @return array<string, AuditReference> Column name to what it refers to.
     */
    public static function auditReferences(): array;

    /**
     * The kind of record, as the trail names it: `person`, `membership`.
     */
    public function auditRecordKind(): string;
}
