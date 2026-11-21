<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\SeenClasses;
use App\Support\PublicId;

/**
 * Whose holdings of roles a caller may be told of (docs/design.md SEC-10, SEC-11, R129). A holding names
 * its person whole, so it is an answer about that person, given only to a caller who may see the person's
 * name, as the permission function answers for that person. A caller always sees their own. An operation
 * whose path names such a person answers as not found, in the API layer's step for records; a list keeps
 * to the holdings of the people the caller may name before it is paged, so its pages and its cursors
 * count nobody else. A person named beside an answer's subject by their id alone, such as who started a
 * run, is named only to a caller who may see their name, by the same question ({@see self::idsShownTo()}).
 */
final readonly class HoldingNames
{
    /**
     * @param  PermissionAnswer  $permissions  Says which classes the caller sees of a person.
     * @param  SeenClasses  $seen  Keeps what the caller sees of each person for their request, so the answer does not ask it again.
     */
    public function __construct(private PermissionAnswer $permissions, private SeenClasses $seen) {}

    /**
     * Whether the caller may see a person's name, and so their holdings, asked once a person.
     *
     * @param  Caller  $caller  Who is calling.
     * @return \Closure(Person): bool
     */
    public function shownTo(Caller $caller): \Closure
    {
        $byId = $this->idsShownTo($caller);

        return static fn (Person $person): bool => $byId($person->publicId());
    }

    /**
     * Whether the caller may see the name of a person known by their id, asked once a person.
     *
     * @param  Caller  $caller  Who is calling.
     * @return \Closure(PublicId): bool
     */
    public function idsShownTo(Caller $caller): \Closure
    {
        return fn (PublicId $personId): bool => in_array(VisibilityClass::Name, $this->seen->of($caller, $personId, fn (): array => $this->permissions->visibleClasses($caller, $personId)), true);
    }
}
