<?php

declare(strict_types=1);

namespace App\Services\Reports\Lists;

use App\Contracts\AuditReadAllowance;
use App\Enums\Catalogue\VisibilityClass;

/**
 * What the audit trail's report may see of a person's sensitive values: none (docs/design.md AUD-7,
 * R159). A run is kept and read again later, and exported, so a value whose sight depends on who reads
 * it today is never kept in it: the report gives each field's name, and an ordinary field's values alone.
 */
final readonly class NoSensitiveValues implements AuditReadAllowance
{
    /**
     * Never.
     *
     * @param  string  $personId  The person.
     * @param  VisibilityClass  $class  The class of the field.
     */
    #[\Override]
    public function canSee(string $personId, VisibilityClass $class): bool
    {
        return false;
    }
}
