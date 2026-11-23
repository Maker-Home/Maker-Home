<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Http\Resources\People\RetiredProfileField;
use App\Models\People\ProfileField as ProfileFieldRecord;
use App\Services\People\ProfileFields;

/**
 * Retire a field the organization defines (docs/design.md MEM-13): from now on it is listed nowhere,
 * takes no value and shows none, in a profile or in the website directory, and its key is never used again.
 * Every person's value of it is removed in the same change, each recorded in the audit trail, and the
 * answer says how many: a value nobody could read or clear again would be personal data kept for nothing.
 */
final readonly class RetireProfileField
{
    /**
     * @param  ProfileFields  $fields  The fields.
     */
    public function __construct(private ProfileFields $fields) {}

    /**
     * Retire it.
     *
     * @param  ProfileFieldRecord  $profileFieldKey  The field in use the path names.
     */
    public function __invoke(ProfileFieldRecord $profileFieldKey): RetiredProfileField
    {
        return new RetiredProfileField($profileFieldKey->key, $this->fields->retire($profileFieldKey));
    }
}
