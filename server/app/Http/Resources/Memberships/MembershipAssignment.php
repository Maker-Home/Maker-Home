<?php

declare(strict_types=1);

namespace App\Http\Resources\Memberships;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Memberships\AssignmentType;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\PublicId;

/**
 * Why a membership was assigned by an admin without charge (docs/design.md MEM-11, SEC-10, AUD-9): part
 * of the holder's record, judged for the holder. The type is the holder's account, which the holder and
 * the adults of their household see; the reason, who assigned it and why it was ended early are what
 * an admin recorded for their own work, so only those who see the admin class of the holder see them.
 */
final readonly class MembershipAssignment implements PersonRecordAnswer
{
    /**
     * @param  AssignmentType  $type  Sponsored, scholarship or volunteer.
     * @param  string  $reason  The reason, as the admin wrote it.
     * @param  PublicId  $assignedByPersonId  The admin who assigned it.
     * @param  ?string  $endReason  Why an admin ended it early, as they wrote it. Null where nobody did (MEM-11).
     * @param  PublicId  $holderId  The holder, whose record it is; not a field of the answer.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public AssignmentType $type,
        #[Visibility(VisibilityClass::Admin)] public string $reason,
        #[Visibility(VisibilityClass::Admin)] public PublicId $assignedByPersonId,
        #[Visibility(VisibilityClass::Admin)] public ?string $endReason,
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
