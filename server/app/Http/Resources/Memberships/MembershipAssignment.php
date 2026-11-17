<?php

declare(strict_types=1);

namespace App\Http\Resources\Memberships;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Visibility;
use App\Support\PublicId;

/**
 * Why an admin sponsored a membership, and who did (docs/design.md MEM-11, SEC-10, AUD-9): part of the
 * holder's record, judged for the holder. Both are what an admin recorded for their own work, so only
 * those who see the admin class of the holder see them; the holder and their household read only that it
 * is sponsored, from the membership's `assignedWithoutCharge`.
 */
final readonly class MembershipAssignment implements PersonRecordAnswer
{
    /**
     * @param  string  $reason  The reason, as the admin wrote it.
     * @param  PublicId  $assignedByPersonId  The admin who assigned it.
     * @param  PublicId  $holderId  The holder, whose record it is; not a field of the answer.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Admin)] public string $reason,
        #[Visibility(VisibilityClass::Admin)] public PublicId $assignedByPersonId,
        private PublicId $holderId,
    ) {}

    /**
     * The holder.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->holderId;
    }
}
