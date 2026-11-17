<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\Permissions\LimitedReach;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Models\Courses\Course;
use App\Services\Areas\Areas;
use App\Support\Api\Caller;

/**
 * Which certifications a caller reaches by a permission (docs/design.md PRM-5, CERT-1, R608), for a list
 * that keeps to the caller's limits: every one for a caller who holds the permission for every record, and
 * otherwise those under the areas and courses their limited holdings name, as the permission function
 * answers them.
 */
final readonly class CertificationLimits
{
    /**
     * @param  LimitedReach  $limits  Which areas and courses a caller's limited holdings name.
     * @param  Areas  $areas  The areas inside each.
     */
    public function __construct(
        private LimitedReach $limits,
        private Areas $areas,
    ) {}

    /**
     * Null where the caller holds the permission for every record; otherwise what their limits reach,
     * which is nothing where they name nothing or the roles' powers are not live.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission, one a holding may be limited to an area or a course for.
     */
    public function reach(Caller $caller, Permission $permission): ?CertificationReach
    {
        $areas = $this->limits->limitedTo($caller, $permission, HoldingLimitType::Area);
        if ($areas === null) {
            return null;
        }
        $courses = $this->limits->limitedTo($caller, $permission, HoldingLimitType::Course) ?? [];

        return new CertificationReach(
            $this->areas->keysWithin($areas),
            $courses === [] ? [] : array_values(array_map(static fn (mixed $key): int => (int) $key, Course::query()->whereIn('public_id', $courses)->pluck('id')->all())),
        );
    }
}
