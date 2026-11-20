<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Models\Permissions\Role;

/**
 * What one person holds now through their roles and their certifications (docs/design.md PRM-1, PRM-4,
 * PRM-5, PRM-8): each permission with the roles and the certifications that give it, and the roles and
 * the certifications they hold. A person holds several and has the most any gives.
 *
 * A limited source is kept apart (PRM-5): a role held with a limit, or a certification whose permissions
 * reach its area or its course. It gives only the permissions it carries that may be limited to its type,
 * each listed under the limit with its source, reaching only what is under that limit, and nothing else.
 * A permission a source with no limit gives as well is held everywhere, and its limits no longer matter.
 *
 * A certification never counts as the role held: what reads the roles held ({@see rolesHeldWhole()},
 * {@see holdingsOf()}, `whole`) reads roles alone, so a certification puts nobody in a set of people, a
 * notice's audience or a queue's workers, reaches no record given to a role, and makes nobody a system
 * admin.
 */
final readonly class PersonHoldings
{
    /**
     * @param  array<string, list<Role>>  $given  Permission key to the roles that give it everywhere, in the catalogue's order.
     * @param  list<Role>  $roles  The roles the person holds, oldest first, by any holding that gives something,
     *                             limited or not.
     * @param  array<string, list<LimitedGiving>>  $limited  Permission key to the limited sources that give it only under their limit,
     *                                                       for a permission no source gives everywhere, in the catalogue's order.
     * @param  array<int, list<int>>  $whole  Role row key to the row keys of the person's holdings of it with no
     *                                        limit, the holdings that count as the role held.
     * @param  array<string, list<Certification>>  $certified  Permission key to the certifications that give it everywhere, in the catalogue's order.
     * @param  list<Certification>  $certifications  The certifications the person holds that count now and give something,
     *                                               within a limit or not, in the order of their holdings.
     * @param  array<int, list<int>>  $certifiedHoldings  Certification row key to the row keys of the person's holdings of
     *                                                    it that give its permissions everywhere.
     */
    public function __construct(
        public array $given,
        public array $roles,
        public array $limited = [],
        public array $whole = [],
        public array $certified = [],
        public array $certifications = [],
        public array $certifiedHoldings = [],
    ) {}

    /**
     * Nothing held.
     */
    public static function none(): self
    {
        return new self([], []);
    }

    /**
     * Whether a role or a certification gives the permission everywhere.
     *
     * @param  Permission  $permission  The permission.
     */
    public function gives(Permission $permission): bool
    {
        return isset($this->given[$permission->value]) || isset($this->certified[$permission->value]);
    }

    /**
     * Whether a role gives the permission everywhere, whatever the person's certifications give.
     *
     * @param  Permission  $permission  The permission.
     */
    public function givesByRole(Permission $permission): bool
    {
        return isset($this->given[$permission->value]);
    }

    /**
     * The roles that give the permission everywhere.
     *
     * @param  Permission  $permission  The permission.
     * @return list<Role>
     */
    public function rolesGiving(Permission $permission): array
    {
        return $this->given[$permission->value] ?? [];
    }

    /**
     * The certifications that give the permission everywhere.
     *
     * @param  Permission  $permission  The permission.
     * @return list<Certification>
     */
    public function certificationsGiving(Permission $permission): array
    {
        return $this->certified[$permission->value] ?? [];
    }

    /**
     * The holdings that give the permission everywhere, of roles and of certifications: the ones a use of
     * it stamps.
     *
     * @param  Permission  $permission  The permission.
     * @return list<HoldingRef>
     */
    public function holdingsGiving(Permission $permission): array
    {
        $refs = $this->holdingsOf($this->rolesGiving($permission));
        foreach ($this->certificationsGiving($permission) as $certification) {
            foreach ($this->certifiedHoldings[$certification->id] ?? [] as $holdingKey) {
                $refs[] = HoldingRef::certificationHolding($holdingKey);
            }
        }

        return HoldingRef::distinct($refs);
    }

    /**
     * The person's holdings with no limit of some roles: a certification is never among them.
     *
     * @param  list<Role>  $roles  The roles.
     * @return list<HoldingRef>
     */
    public function holdingsOf(array $roles): array
    {
        $refs = [];
        foreach ($roles as $role) {
            foreach ($this->whole[$role->id] ?? [] as $grantKey) {
                $refs[] = HoldingRef::roleGrant($grantKey);
            }
        }

        return HoldingRef::distinct($refs);
    }

    /**
     * The limited sources that give the permission only under their limits: none where a role or a
     * certification gives it everywhere.
     *
     * @param  Permission  $permission  The permission.
     * @return list<LimitedGiving>
     */
    public function givesWithin(Permission $permission): array
    {
        return $this->limited[$permission->value] ?? [];
    }

    /**
     * The roles held by a holding with no limit, which count as the role held: a record given to a role
     * is reached through these alone, and never through a certification.
     *
     * @return list<Role>
     */
    public function rolesHeldWhole(): array
    {
        return array_values(array_filter($this->roles, fn (Role $role): bool => isset($this->whole[$role->id])));
    }

    /**
     * The row keys of the roles held.
     *
     * @return list<int>
     */
    public function roleKeys(): array
    {
        return array_map(static fn (Role $role): int => $role->id, $this->roles);
    }

    /**
     * Whether any role or certification gives the person anything, within a limit or not: whether they
     * hold an admin's powers, which ask a second factor (SEC-2). A certification that carries nothing
     * gives nothing, and asks nothing.
     */
    public function holdsAnySource(): bool
    {
        return $this->roles !== [] || $this->certifications !== [];
    }
}
