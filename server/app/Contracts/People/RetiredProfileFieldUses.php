<?php

declare(strict_types=1);

namespace App\Contracts\People;

use App\Models\People\ProfileField;

/**
 * What another part keeps that names one of the organization's fields, told when the field is retired
 * (docs/design.md MEM-13): inside the change that retires it, so nothing names a retired field after.
 */
interface RetiredProfileFieldUses
{
    /**
     * Forget the field wherever this part names it, inside the caller's transaction, through the audit path.
     *
     * @param  ProfileField  $field  The field, retired.
     */
    public function handleFieldRetired(ProfileField $field): void;
}
