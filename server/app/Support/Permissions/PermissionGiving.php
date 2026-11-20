<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Enums\Catalogue\Permission;

/**
 * One permission a holding gives, everywhere or only under one limit (docs/design.md PRM-5).
 *
 * {@see within()} is the one rule of what a source gives under its limits, for a role held with a limit
 * and a certification whose permissions reach its area or its course alike: a source with no limit gives
 * everything it carries everywhere; a limited one gives each permission it carries that may be limited to
 * a limit's type ({@see HoldingLimit::limits()}), under that limit, and nothing else of what it carries.
 * A permission given only within a limit ({@see Permission::givenOnlyWithinLimit()}) is given by no source
 * with no limit: held everywhere, it gives nothing.
 */
final readonly class PermissionGiving
{
    /**
     * @param  Permission  $permission  The permission.
     * @param  ?HoldingLimit  $limit  The limit it is given under; null for everywhere.
     */
    public function __construct(
        public Permission $permission,
        public ?HoldingLimit $limit,
    ) {}

    /**
     * What a source that carries some permissions gives, within some limits or none.
     *
     * @param  list<Permission>  $carried  What the source carries, in the catalogue's order.
     * @param  ?list<HoldingLimit>  $limits  The limits it is held under; null for everywhere, and none
     *                                       for a limit whose record is gone, which gives nothing.
     * @return list<self> In the catalogue's order, each limit's in the order the limits are given.
     */
    public static function within(array $carried, ?array $limits): array
    {
        $givings = [];
        foreach ($carried as $permission) {
            if ($limits === null) {
                if (! $permission->givenOnlyWithinLimit()) {
                    $givings[] = new self($permission, null);
                }

                continue;
            }
            foreach ($limits as $limit) {
                if ($limit->limits($permission)) {
                    $givings[] = new self($permission, $limit);
                }
            }
        }

        return $givings;
    }
}
