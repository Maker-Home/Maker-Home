<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Enums\AuditClass;

/**
 * One field's change in an entry as a reader is shown it (AUD-9). `shown` says whether before and after
 * are given: never for a secret field, and for a sensitive one only when its kept-apart values still
 * exist and the caller may see them. `hasBefore` and `hasAfter` say which of the two a shown change has:
 * a record made has no before and one removed no after.
 */
final readonly class AuditFieldChange
{
    /**
     * @param  string  $field  The field: the camelCase of its column, as the API names it.
     * @param  AuditClass  $auditClass  Its class.
     * @param  bool  $shown  Whether its values are given.
     * @param  bool  $hasBefore  Whether a value before is given.
     * @param  string|int|bool|null  $before  The value before.
     * @param  bool  $hasAfter  Whether a value after is given.
     * @param  string|int|bool|null  $after  The value after.
     */
    public function __construct(
        public string $field,
        public AuditClass $auditClass,
        public bool $shown,
        public bool $hasBefore = false,
        public string|int|bool|null $before = null,
        public bool $hasAfter = false,
        public string|int|bool|null $after = null,
    ) {}
}
