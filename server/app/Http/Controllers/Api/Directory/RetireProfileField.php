<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Directory;

use App\Models\People\ProfileField as ProfileFieldRecord;
use App\Services\People\ProfileFields;

/**
 * Retire a field the organization defines (docs/design.md MEM-13): from now on it is listed nowhere,
 * takes no value and shows none, in a profile or in the directory. The values set before are kept as
 * they were, and its key is never used again.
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
    public function __invoke(ProfileFieldRecord $profileFieldKey): null
    {
        $this->fields->retire($profileFieldKey);

        return null;
    }
}
