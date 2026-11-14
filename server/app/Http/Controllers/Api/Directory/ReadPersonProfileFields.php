<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Directory;

use App\Http\Resources\Directory\PersonProfileFields;
use App\Models\People\Person;
use App\Services\People\ProfileFields;

/**
 * Read a person's values of the fields the organization defines (docs/design.md MEM-13, PRM-15, D187): the
 * person reads their own, a guardian a child's, and an admin anyone's, each given only the values of the
 * classes they see of the person. A person the caller may not see is not found.
 */
final readonly class ReadPersonProfileFields
{
    /**
     * @param  ProfileFields  $fields  The fields and their values.
     */
    public function __construct(private ProfileFields $fields) {}

    /**
     * The person's values.
     *
     * @param  Person  $personId  The person the path names.
     */
    public function __invoke(Person $personId): PersonProfileFields
    {
        return PersonProfileFields::of($personId, $this->fields->valuesOf($personId));
    }
}
