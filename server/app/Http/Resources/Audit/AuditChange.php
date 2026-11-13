<?php

declare(strict_types=1);

namespace App\Http\Resources\Audit;

use App\Enums\AuditClass;

/**
 * One field's change in an audit entry, as its audit class allows (docs/design.md AUD-9). Before and
 * after are always there, and null when there is none: for a secret field, for a sensitive one whose
 * values were removed or that the caller may not see, before a record was made and after it was removed.
 */
final readonly class AuditChange
{
    /**
     * @param  string  $field  The field, as the API names it.
     * @param  AuditClass  $auditClass  Its audit class.
     * @param  string|int|bool|null  $before  The value before; null when there is none to show.
     * @param  string|int|bool|null  $after  The value after; null when there is none to show.
     */
    public function __construct(
        public string $field,
        public AuditClass $auditClass,
        public string|int|bool|null $before,
        public string|int|bool|null $after,
    ) {}
}
