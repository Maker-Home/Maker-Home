<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Contracts\Permissions\VisibleClassesOfMany;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Support\Api\Caller;

/**
 * Whether a caller may see the names of the admins a page of cases or notes names (docs/design.md SEC-10,
 * R129): who holds a case and who wrote a note are named only to a caller who may see their name, asked
 * of the one permission function for them all at once, so a page costs what one admin does.
 */
final readonly class RecoveryAdminNames
{
    /**
     * @param  VisibleClassesOfMany  $many  The classes the caller sees of many people at once.
     */
    public function __construct(private VisibleClassesOfMany $many) {}

    /**
     * Whether the caller may see each of some admins' names.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<Person>  $admins  The admins a page names.
     * @return \Closure(Person): bool Whether the caller may see a person's name; false for one not among them.
     */
    public function shownTo(Caller $caller, array $admins): \Closure
    {
        $shown = [];
        if ($admins !== []) {
            foreach ($this->many->visibleClassesOfMany($caller, $admins) as $personId => $seen) {
                $shown[(string) $personId] = in_array(VisibilityClass::Name, $seen, true);
            }
        }

        return static fn (Person $person): bool => $shown[$person->public_id] ?? false;
    }
}
