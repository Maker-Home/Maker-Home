<?php

declare(strict_types=1);

namespace App\Http\Resources\Memberships;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Reference;
use App\Support\Api\Visibility;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * Why an admin sponsored a membership, and who did (MEM-11, SEC-10, AUD-9): part of the
 * holder's record, judged for the holder. Both are what an admin recorded for their own work, so only
 * those who see the admin class of the holder see them; the holder and their household read only that it
 * is sponsored, from the membership's `assignedWithoutCharge`.
 */
#[Example(['reason' => 'Volunteer coordinator for the open house.', 'assignedByPersonId' => 'Wd8fJ5kE'])]
final readonly class MembershipAssignment implements PersonRecordResource
{
    /**
     * @param  string  $reason  The reason, as the admin wrote it.
     * @param  ?PublicId  $assignedByPersonId  The admin who assigned it; null where an integration key did.
     * @param  ?Reference  $assignedByIntegrationKey  The integration key that assigned it, where a key did; null where a person did.
     * @param  PublicId  $holderId  The holder, whose record it is; not a field of the answer.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Admin)] public string $reason,
        #[Visibility(VisibilityClass::Admin)] public ?PublicId $assignedByPersonId,
        #[Visibility(VisibilityClass::Admin)] #[References('integrationKey')] public ?Reference $assignedByIntegrationKey,
        private PublicId $holderId,
    ) {}

    /**
     * The holder.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->holderId;
    }
}
