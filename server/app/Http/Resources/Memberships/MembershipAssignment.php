<?php

declare(strict_types=1);

namespace App\Http\Resources\Memberships;

use App\Enums\Memberships\AssignmentKind;
use App\Support\PublicId;

/**
 * Why a membership was assigned by an admin without charge (docs/design.md MEM-11).
 */
final readonly class MembershipAssignment
{
    /**
     * @param  AssignmentKind  $kind  Sponsored, scholarship or volunteer.
     * @param  string  $reason  The reason, as the admin wrote it.
     * @param  PublicId  $assignedByPersonId  The admin who assigned it.
     */
    public function __construct(
        public AssignmentKind $kind,
        public string $reason,
        public PublicId $assignedByPersonId,
    ) {}
}
