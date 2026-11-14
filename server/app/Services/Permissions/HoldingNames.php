<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Support\Api\Caller;

/**
 * Whose holdings of roles a caller may be told of (docs/design.md SEC-10, SEC-11, R129). A holding names
 * its person whole, so it is an answer about that person, given only to a caller who may see the person's
 * name, as the permission function answers for that person. A caller always sees their own. An operation
 * whose path names such a person answers as not found, in the API layer's step for records; a list keeps
 * to the holdings of the people the caller may name before it is paged, so its pages and its cursors
 * count nobody else.
 */
final readonly class HoldingNames
{
    /**
     * @param  PermissionAnswer  $permissions  Says which classes the caller sees of a person.
     */
    public function __construct(private PermissionAnswer $permissions) {}

    /**
     * Whether the caller may see a person's name, and so their holdings, asked once a person.
     *
     * @param  Caller  $caller  Who is calling.
     * @return \Closure(Person): bool
     */
    public function shownTo(Caller $caller): \Closure
    {
        $known = [];

        return function (Person $person) use ($caller, &$known): bool {
            return $known[$person->public_id] ??= in_array(VisibilityClass::Name, $this->permissions->visibleClasses($caller, $person->publicId()), true);
        };
    }
}
