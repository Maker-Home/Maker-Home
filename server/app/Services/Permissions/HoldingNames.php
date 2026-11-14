<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Support\Api\Caller;

/**
 * Whether a caller may be told about a person's holdings of roles (docs/design.md SEC-10, SEC-11, R129).
 * A holding names its person whole, so it is an answer about that person, given only to a caller who may
 * see the person's name, as the permission function answers for that person. A caller always sees their
 * own. An operation whose path names a person whose name the caller may not see answers as not found,
 * before anything is done; a list leaves such a holding out by itself, in the answer writer.
 */
final readonly class HoldingNames
{
    /**
     * @param  PermissionAnswer  $permissions  Says which classes the caller sees of a person.
     */
    public function __construct(private PermissionAnswer $permissions) {}

    /**
     * Whether the caller may see the person's name, and so their holdings.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Person  $person  The person the holdings are of.
     */
    public function shown(Caller $caller, Person $person): bool
    {
        return in_array(VisibilityClass::Name, $this->permissions->visibleClasses($caller, $person->publicId()), true);
    }
}
