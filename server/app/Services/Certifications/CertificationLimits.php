<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\Permissions\LimitedAuthorization;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Services\Areas\Areas;
use App\Services\Permissions\RowsAuthorization;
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
     * @param  LimitedAuthorization  $limits  Which areas and courses a caller's limited holdings name.
     * @param  Areas  $areas  The areas inside each.
     */
    public function __construct(
        private LimitedAuthorization $limits,
        private Areas $areas,
    ) {}

    /**
     * Null where the caller holds the permission for every record; otherwise what their limits reach,
     * which is nothing where they name nothing or the roles' powers are not live.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission, one a holding may be limited to an area or a course for.
     */
    public function getAuthorization(Caller $caller, Permission $permission): ?CertificationAuthorization
    {
        $areas = $this->limits->listLimitedRecordIds($caller, $permission, HoldingLimitType::Area);
        if ($areas === null) {
            return null;
        }
        $courses = $this->limits->listLimitedRecordIds($caller, $permission, HoldingLimitType::Course) ?? [];

        return new CertificationAuthorization(
            $this->areas->keysWithin($areas),
            $courses === [] ? [] : array_values(array_map(static fn (mixed $key): int => (int) $key, Course::query()->whereIn('public_id', $courses)->pluck('id')->all())),
        );
    }

    /**
     * What a list's reach ({@see RowsAuthorization}) gives of one person's holdings to a caller who does not reach every
     * row: the certifications of the areas of their limits and every area inside them, and those a
     * limited course grants or refreshes only where the person is that course's student, both together, as a
     * holding read by its id is reached (PRM-5).
     *
     * @param  RowsAuthorization  $rows  The list's reach for the caller.
     * @param  Person  $person  The person whose holdings are listed.
     */
    public function ofPerson(RowsAuthorization $rows, Person $person): CertificationAuthorization
    {
        $courses = [];
        foreach ($rows->students as $courseKey => $students) {
            if (in_array($person->id, $students, true)) {
                $courses[] = $courseKey;
            }
        }

        return new CertificationAuthorization($this->areas->keysWithin($rows->limitIds(HoldingLimitType::Area)), $courses);
    }
}
