<?php

declare(strict_types=1);

namespace App\Http\Resources\Violations;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\Permission;
use App\Enums\Violations\ViolationState;
use App\Http\Requests\Violations\ViolationFields;
use App\Http\Resources\Reference;
use App\Models\Violations\Violation as ViolationRecord;
use App\Services\Violations\ViolationFiles;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\AtMost;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\References;
use App\Support\Contract\ShownForRecord;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * A violation, as the API gives it (VIO-2 to VIO-8, SEC-10): its type, when it happened, the
 * words for the person, where it stands now and until when it counts, and whether it was withdrawn. It belongs
 * to its person. What only admins read is given only to a caller who reads violations for this one (VIO-7):
 * who recorded it, what happened, what follows, where, the links, the files, the points, whether the person is
 * told, who withdrew it and why, and the review. A person reading their own told violations is given the rest
 * alone.
 */
#[Example(['id' => 'Bs5kD8tL', 'personId' => 'Lt4wQ9zN', 'occurredAt' => '2030-05-04T18:30:00Z', 'wordsForPerson' => null, 'state' => 'counting', 'countsUntil' => '2030-08-02T18:30:00Z', 'withdrawnAt' => null, 'points' => 2, 'personIsTold' => true, 'happened' => 'Left the CNC router running unattended.', 'consequence' => 'A talk with the shop steward.', 'links' => ['https://www.example.org/safety-rules'], 'recordedAt' => '2030-05-04T19:00:00Z', 'withdrawReason' => null])]
final readonly class Violation implements PersonRecordResource, ShownForRecord
{
    /**
     * @param  PublicId  $id  The violation's id.
     * @param  PublicId  $personId  Whose it is.
     * @param  Reference  $violationType  Its type, by id and name.
     * @param  \DateTimeInterface  $occurredAt  When it happened.
     * @param  ?string  $wordsForPerson  The words for the person; null for none.
     * @param  ViolationState  $state  Where it stands now: counting, expired, or withdrawn. Derived (VIO-3).
     * @param  \DateTimeInterface  $countsUntil  The moment it stops counting: when it happened and its days after. A withdrawn one counts for nothing from its withdrawal.
     * @param  ?\DateTimeInterface  $withdrawnAt  When it was withdrawn; null while it is not.
     * @param  ?int  $points  What it adds to its person's points while it counts, as its type gave them when it was recorded.
     * @param  ?bool  $personIsTold  Whether the person was told of it, as its type said when it was recorded.
     * @param  ?string  $happened  What happened, the admins' words.
     * @param  ?string  $consequence  What follows; null for none.
     * @param  ?Reference  $area  Where it happened, an area; null for none.
     * @param  ?Reference  $tool  Where it happened, a tool; null for none.
     * @param  ?list<string>  $links  Up to ten https addresses, in order.
     * @param  ?Reference  $recordedBy  Who recorded it; null where an integration key or the system did.
     * @param  ?Reference  $recordedByIntegrationKey  The integration key that recorded it; null otherwise.
     * @param  ?\DateTimeInterface  $recordedAt  When it was recorded.
     * @param  ?Reference  $withdrawnBy  Who withdrew it; null where it is not withdrawn, or a key or the system did.
     * @param  ?Reference  $withdrawnByIntegrationKey  The integration key that withdrew it; null otherwise.
     * @param  ?string  $withdrawReason  Why it was withdrawn; null while it is not.
     * @param  ?ViolationReview  $review  The board's review; null for none.
     * @param  ?list<ViolationFile>  $files  The pictures and PDFs kept as evidence, oldest first. Given by the read alone.
     * @param  ?ViolationRecord  $record  The violation the permission of the fields shown with one is asked of; null where the caller is to be given none of them.
     */
    public function __construct(
        #[AlwaysPresent] public PublicId $id,
        #[AlwaysPresent] public PublicId $personId,
        #[AlwaysPresent] #[References('violationType')] public Reference $violationType,
        #[AlwaysPresent] public \DateTimeInterface $occurredAt,
        #[AlwaysPresent] public ?string $wordsForPerson,
        #[AlwaysPresent] #[Derived] public ViolationState $state,
        #[AlwaysPresent] public \DateTimeInterface $countsUntil,
        #[AlwaysPresent] public ?\DateTimeInterface $withdrawnAt,
        #[ShownWith(Permission::MembersViolationView)] public ?int $points,
        #[ShownWith(Permission::MembersViolationView)] public ?bool $personIsTold,
        #[ShownWith(Permission::MembersViolationView)] public ?string $happened,
        #[ShownWith(Permission::MembersViolationView)] public ?string $consequence,
        #[ShownWith(Permission::MembersViolationView)] #[References('area')] public ?Reference $area,
        #[ShownWith(Permission::MembersViolationView)] #[References('tool')] public ?Reference $tool,
        #[ShownWith(Permission::MembersViolationView)] #[AtMost(ViolationFields::MOST_LINKS)] public ?array $links,
        #[ShownWith(Permission::MembersViolationView)] #[References('person')] public ?Reference $recordedBy,
        #[ShownWith(Permission::MembersViolationView)] #[References('integrationKey')] public ?Reference $recordedByIntegrationKey,
        #[ShownWith(Permission::MembersViolationView)] public ?\DateTimeInterface $recordedAt,
        #[ShownWith(Permission::MembersViolationView)] #[References('person')] public ?Reference $withdrawnBy,
        #[ShownWith(Permission::MembersViolationView)] #[References('integrationKey')] public ?Reference $withdrawnByIntegrationKey,
        #[ShownWith(Permission::MembersViolationView)] public ?string $withdrawReason,
        #[ShownWith(Permission::MembersViolationView)] public ?ViolationReview $review,
        /** @var list<ViolationFile> The pictures and PDFs kept as evidence, oldest first. */
        #[ShownWith(Permission::MembersViolationView)] #[ReadAlone] #[AtMost(ViolationFiles::MOST)] public ?array $files,
        private ?ViolationRecord $record = null,
    ) {}

    /**
     * The person whose violation it is.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->personId;
    }

    /**
     * The violation the permission of the admins' fields is asked of: its own read, which a steward holds for
     * the violations under their area.
     */
    #[\Override]
    public function shownFor(): ?object
    {
        return $this->record;
    }
}
