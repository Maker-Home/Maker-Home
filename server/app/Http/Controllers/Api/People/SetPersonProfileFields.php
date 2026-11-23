<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Contracts\PermissionAnswer;
use App\Http\Requests\People\SetPersonProfileFieldsRequest;
use App\Http\Resources\People\Person;
use App\Models\People\Person as PersonRecord;
use App\Services\People\PersonViews;
use App\Services\People\ProfileFields;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Set or clear some of a person's values of the fields the organization defines (docs/design.md MEM-13,
 * PRM-15): the person sets their own, a guardian a child's, and an admin anyone's, each only the values of
 * the classes they see of the person, so nobody writes a value they cannot read back. All the values sent
 * are set, or none. A value whose text changes keeps whether it shows in the website directory; a value set anew
 * does not show there until the person chooses it. The person is answered as their read now gives them, with
 * their new tag (API-26).
 */
final readonly class SetPersonProfileFields
{
    /**
     * @param  ProfileFields  $fields  The fields and their values.
     * @param  PermissionAnswer  $permissions  Which classes of the person's fields the caller sees.
     * @param  PersonViews  $views  Reads what the answer says.
     */
    public function __construct(
        private ProfileFields $fields,
        private PermissionAnswer $permissions,
        private PersonViews $views,
    ) {}

    /**
     * Set them.
     *
     * @param  SetPersonProfileFieldsRequest  $request  The values.
     * @param  PersonRecord  $personId  The person the path names.
     * @return Person|Refusal The person, as their read now gives them; A refusal with code `malformed` naming each value of a field not
     *                        in use, or of a class the caller does not see of the person.
     */
    public function __invoke(SetPersonProfileFieldsRequest $request, PersonRecord $personId): Person|Refusal
    {
        $set = $this->fields->set($personId, $request->values(), $this->permissions->visibleClasses(Caller::of($request), $personId->publicId()));
        if ($set instanceof Refusal) {
            return $set;
        }

        return Person::of($this->views->of($personId, Caller::of($request)));
    }
}
