<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Support\Api\Caller;

/**
 * Which classes of the fields of many people a caller may see (docs/design.md SEC-10, R106), answered
 * by the permission function exactly as it answers for one person, and read for them all at once: the
 * caller's holdings once, and the relationships to every person in a few reads however many there are.
 * For a list that shows or filters many people, so that what one call costs does not grow with them.
 */
interface VisibleClassesOfMany
{
    /**
     * The classes each person's fields are seen in by the caller.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<Person>  $people  The people.
     * @return array<string, list<VisibilityClass>> By each person's public id.
     */
    public function visibleClassesOfMany(Caller $caller, array $people): array;
}
