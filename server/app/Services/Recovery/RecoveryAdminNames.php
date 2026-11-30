<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Models\People\Person;
use App\Services\Permissions\HoldingNames;
use App\Support\Api\Caller;

/**
 * Whether a caller may see the names of the admins a page of cases or notes names (docs/design.md SEC-10,
 * R129): who holds a case and who wrote a note are named only to a caller signed in or an integration key, asked
 * of the one permission function for them all at once, so a page costs what one admin does.
 */
final readonly class RecoveryAdminNames
{
    /**
     * @param  HoldingNames  $names  The one rule of a person an answer mentions.
     */
    public function __construct(private HoldingNames $names) {}

    /**
     * Whether the caller is told of each of some admins a page mentions.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<Person>  $admins  The admins a page names.
     * @return \Closure(Person): bool Whether the caller is told of a person.
     */
    public function shownTo(Caller $caller, array $admins): \Closure
    {
        return $this->names->shownTo($caller);
    }
}
