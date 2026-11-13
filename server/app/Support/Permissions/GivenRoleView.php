<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;

/**
 * One holding of a role with what its answer names (docs/design.md PRM-4, PRM-8): the holding, its
 * role, its holder, and who gave it.
 */
final readonly class GivenRoleView
{
    /**
     * @param  RoleGrant  $grant  The holding.
     * @param  Role  $role  Its role.
     * @param  Person  $person  Who holds it.
     * @param  ?Person  $givenBy  Who gave it; null where the command line or the system did.
     * @param  ?\DateTimeImmutable  $lastUsedAt  When the role last allowed the holder something; null when never.
     */
    public function __construct(
        public RoleGrant $grant,
        public Role $role,
        public Person $person,
        public ?Person $givenBy,
        public ?\DateTimeImmutable $lastUsedAt = null,
    ) {}
}
