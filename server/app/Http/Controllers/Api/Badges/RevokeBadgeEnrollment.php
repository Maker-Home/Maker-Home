<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Badges;

use App\Http\Resources\Badges\BadgeEnrollment;
use App\Models\Badges\BadgeEnrollment as BadgeEnrollmentRecord;
use App\Models\People\Person;
use App\Services\Badges\BadgeEnrollments;

/**
 * Revoke a phone enrolled for a person's badge (docs/design.md ACC-28, POR-5, ACC-18): the person does it
 * from Sign-in and security for a lost phone, or when signing out on that phone, and an admin with the
 * permission does it for them. The phone's next scan is refused as not enrolled, and it is never brought
 * back. A second revoke answers as the first and changes nothing. An enrollment of another person than
 * the path's is not found. An admin revoking another person's is asked a recent reauthentication.
 */
final readonly class RevokeBadgeEnrollment
{
    /**
     * @param  BadgeEnrollments  $enrollments  Revokes the enrollment.
     */
    public function __construct(private BadgeEnrollments $enrollments) {}

    /**
     * Revoke it.
     *
     * @param  Person  $personId  The person the path named.
     * @param  BadgeEnrollmentRecord  $badgeEnrollmentId  Their enrollment the path named.
     */
    public function __invoke(Person $personId, BadgeEnrollmentRecord $badgeEnrollmentId): BadgeEnrollment
    {
        $revoked = $this->enrollments->revoke($badgeEnrollmentId);

        return BadgeEnrollment::of($revoked, $this->enrollments->lastUsed([$revoked])[$revoked->id] ?? null);
    }
}
