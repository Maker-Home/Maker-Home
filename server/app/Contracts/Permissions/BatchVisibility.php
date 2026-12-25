<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\PublicId;

/**
 * Which classes of the fields of many people a caller may see (SEC-10, QUE-2), answered
 * by the permission function exactly as it answers for one person, and read for them all at once: the
 * caller's holdings once, and the relationships to every person in a few reads however many there are.
 * For a list that shows or filters many people, so that what one call costs does not grow with them.
 */
interface BatchVisibility
{
    /**
     * The classes each person's fields are seen in by the caller.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<Person>  $people  The people.
     * @return array<string, list<VisibilityClass>> By each person's public id.
     */
    public function listVisibleClasses(Caller $caller, array $people): array;

    /**
     * The classes each person's fields are seen in by the caller, for people known by their public ids alone, as
     * {@see listVisibleClasses()} answers for them: the people read once for them all, and only where a relationship
     * to them could show a class. Where they are read, an id that names nobody is left out, to be asked alone.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<PublicId>  $personIds  The people's public ids.
     * @return array<string, list<VisibilityClass>> By each person's public id.
     */
    public function listVisibleClassesOfIds(Caller $caller, array $personIds): array;
}
