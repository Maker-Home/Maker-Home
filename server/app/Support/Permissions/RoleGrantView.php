<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Http\Resources\Reference;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;

/**
 * One holding of a role with what its answer names (docs/design.md PRM-4, PRM-8): the holding, its
 * role, its holder, and who gave it: a person, an integration key, or neither for the command line.
 */
final readonly class RoleGrantView
{
    /**
     * @param  RoleGrant  $grant  The holding.
     * @param  Role  $role  Its role.
     * @param  Person  $person  Who holds it.
     * @param  ?Person  $grantedBy  Who gave it; null where the command line or the system did.
     * @param  ?\DateTimeImmutable  $lastUsedAt  When the role last allowed the holder something; null when never.
     * @param  ?Reference  $grantedByIntegrationKey  The integration key that gave it; null where a person, the command line or the system did.
     * @param  ?GrantNeeds  $needs  What it lacks of the certifications its role needs, and when what it has stops (PRM-7); null where it was not read, which answers that it lacks nothing.
     */
    public function __construct(
        public RoleGrant $grant,
        public Role $role,
        public Person $person,
        public ?Person $grantedBy,
        public ?\DateTimeImmutable $lastUsedAt = null,
        public ?Reference $grantedByIntegrationKey = null,
        public ?GrantNeeds $needs = null,
    ) {}
}
