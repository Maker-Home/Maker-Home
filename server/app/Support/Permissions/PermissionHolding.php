<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Models\People\Person;
use App\Models\Permissions\Role;

/**
 * One person who holds a permission through their roles, with the roles that give it (docs/design.md
 * PRM-8).
 */
final readonly class PermissionHolding
{
    /**
     * @param  Person  $person  The person.
     * @param  list<Role>  $roles  The roles of theirs that give it.
     */
    public function __construct(
        public Person $person,
        public array $roles,
    ) {}
}
