<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Enums\Catalogue\VisibilityClass;

/**
 * What one caller may see of the trail, as the permission answer gives it (docs/design.md PRM-11, AUD-7,
 * AUD-9). The audit reader is handed one with every read and decides nothing about permission itself.
 *
 * An entry's ordinary values are shown to anyone the operation lets read the trail; a secret field's
 * values never exist to show. What varies by caller and by record is a sensitive field's kept-apart
 * values, and those are shown only where the field is a person's: to a caller who may see that field on
 * that person today, by its visibility class (SEC-10). A sensitive field of no person is shown to nobody.
 */
interface AuditReadAllowance
{
    /**
     * Whether the caller may see one visibility class of one person's fields.
     *
     * @param  string  $personId  The person's public id, as the trail names them; a merged record's id
     *                            stands for the person kept (R73).
     * @param  VisibilityClass  $class  The class of the field.
     */
    public function maySee(string $personId, VisibilityClass $class): bool;
}
