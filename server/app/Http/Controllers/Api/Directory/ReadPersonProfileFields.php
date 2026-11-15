<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Directory;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Directory\PersonProfileFields;
use App\Models\People\Person;
use App\Services\Audit\SensitiveReads;
use App\Services\People\ProfileFields;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read a person's values of the fields the organization defines (docs/design.md MEM-13, PRM-15, D187): the
 * person reads their own, a guardian a child's, and an admin anyone's, each given only the values of the
 * classes they see of the person. A person the caller may not see is not found. A role's or a key's read
 * of another person's values is recorded as a sensitive read (AUD-2); a person's read of their own never
 * is.
 */
final readonly class ReadPersonProfileFields
{
    /** The classes the answer carries values of. */
    private const array CLASSES = [VisibilityClass::Name, VisibilityClass::Profile, VisibilityClass::Admin];

    /**
     * @param  ProfileFields  $fields  The fields and their values.
     * @param  SensitiveReads  $readings  Whether the reading is recorded, and records it.
     * @param  PermissionAnswer  $permissions  Which of the person's classes the caller sees.
     */
    public function __construct(
        private ProfileFields $fields,
        private SensitiveReads $readings,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * The person's values.
     *
     * @param  Request  $request  The request, which carries the caller.
     * @param  Person  $personId  The person the path names.
     */
    public function __invoke(Request $request, Person $personId): PersonProfileFields
    {
        $caller = Caller::of($request);
        $seen = $this->permissions->visibleClasses($caller, $personId->publicId());
        $this->readings->record($caller, $personId, array_values(array_filter(self::CLASSES, static fn (VisibilityClass $class): bool => in_array($class, $seen, true))));

        return PersonProfileFields::of($personId, $this->fields->valuesOf($personId));
    }
}
