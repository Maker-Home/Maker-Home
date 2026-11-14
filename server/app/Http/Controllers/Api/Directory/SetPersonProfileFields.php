<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Directory;

use App\Contracts\PermissionAnswer;
use App\Http\Requests\Directory\SetPersonProfileFieldsRequest;
use App\Http\Resources\Directory\PersonProfileFields;
use App\Models\People\Person;
use App\Services\People\ProfileFields;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Set or clear some of a person's values of the fields the organization defines (docs/design.md MEM-13,
 * PRM-15): the person sets their own, a guardian a child's, and an admin anyone's, each only the values of
 * the classes they see of the person, so nobody writes a value they cannot read back. All the values sent
 * are set, or none. A value whose text changes keeps whether it shows in the directory; a value set anew
 * does not show there until the person chooses it.
 */
final readonly class SetPersonProfileFields
{
    /**
     * @param  ProfileFields  $fields  The fields and their values.
     * @param  PermissionAnswer  $permissions  Which classes of the person's fields the caller sees.
     */
    public function __construct(
        private ProfileFields $fields,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Set them.
     *
     * @param  SetPersonProfileFieldsRequest  $request  The values.
     * @param  Person  $personId  The person the path names.
     * @return PersonProfileFields|Refusal A refusal with code `malformed` naming each value of a field not
     *                                     in use, or of a class the caller does not see of the person.
     */
    public function __invoke(SetPersonProfileFieldsRequest $request, Person $personId): PersonProfileFields|Refusal
    {
        $set = $this->fields->set($personId, $request->values(), $this->permissions->visibleClasses(Caller::of($request), $personId->publicId()));
        if ($set instanceof Refusal) {
            return $set;
        }

        return PersonProfileFields::of($personId, $this->fields->valuesOf($personId));
    }
}
