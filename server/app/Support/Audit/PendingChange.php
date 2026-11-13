<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Enums\AuditClass;

/**
 * One field's change, as the audit path saw it at the save, before the trail decides what the entry may
 * hold of it by its class.
 */
final readonly class PendingChange
{
    /**
     * @param  string  $field  The field: the camelCase of its column, as the API names it.
     * @param  AuditClass  $auditClass  Its declared class.
     * @param  bool  $hasBefore  Whether there was a value before: false when the record was made.
     * @param  string|int|bool|null  $before  The value before.
     * @param  bool  $hasAfter  Whether there is a value after: false when the record was removed.
     * @param  string|int|bool|null  $after  The value after.
     */
    public function __construct(
        public string $field,
        public AuditClass $auditClass,
        public bool $hasBefore,
        public string|int|bool|null $before,
        public bool $hasAfter,
        public string|int|bool|null $after,
    ) {}
}
