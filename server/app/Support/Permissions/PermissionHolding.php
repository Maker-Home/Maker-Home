<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Permissions\Role;

/**
 * One person who holds a permission, with the roles and the certifications of theirs that give it
 * (docs/design.md PRM-1, PRM-5, PRM-8). A person who holds it only under limits holds it under those
 * limits alone, and the limits say so; one who holds it everywhere, through either, has none.
 */
final readonly class PermissionHolding
{
    /**
     * @param  Person  $person  The person.
     * @param  list<Role>  $roles  The roles of theirs that give it.
     * @param  list<HoldingLimit>  $limitedTo  The limits it is held under; empty where it is held everywhere.
     * @param  list<Certification>  $certifications  The certifications of theirs that count now and give it.
     */
    public function __construct(
        public Person $person,
        public array $roles,
        public array $limitedTo = [],
        public array $certifications = [],
    ) {}
}
