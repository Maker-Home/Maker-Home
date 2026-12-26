<?php

declare(strict_types=1);

namespace App\Http\Resources\Audit;

use App\Enums\AuditClass;
use App\Support\Contract\Example;

/**
 * One field's change in an audit entry, as its audit class allows (AUD-9). Before and
 * after are always there, and null when there is none: for a secret field, for a sensitive one whose
 * values were removed or that the caller may not see, before a record was made and after it was removed.
 */
#[Example(['field' => 'displayName', 'auditClass' => 'ordinary', 'before' => 'Sam Member', 'after' => 'Samantha Member'])]
final readonly class AuditChange
{
    /**
     * @param  string  $field  The field, as the API names it.
     * @param  AuditClass  $auditClass  What the entry may hold of the field: of a secret one, that it changed and never its value; of a sensitive one, values kept apart from the entry, which can be removed; of an ordinary one, its values. An excluded field never enters an entry.
     * @param  string|int|bool|null  $before  The value before. Null when there is none to show: for a secret field, for a sensitive one whose values were removed or that the caller may not see, and before the record was made.
     * @param  string|int|bool|null  $after  The value after. Null as before is, and after the record was removed.
     */
    public function __construct(
        public string $field,
        public AuditClass $auditClass,
        public string|int|bool|null $before,
        public string|int|bool|null $after,
    ) {}
}
