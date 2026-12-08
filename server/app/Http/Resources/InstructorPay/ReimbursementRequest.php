<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Enums\InstructorPay\ReimbursementRequestState;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A reimbursement request, as the API gives it (docs/design.md INS-9 to INS-12): the instructor who asked, the
 * class, the amount asked, what it was for and the pictures of its receipt; where it stands, worked out from
 * how it ended and whether its line is voided; and, once it ended, when, the treasurer's reason, the amount
 * approved and the line of pay the approval wrote.
 */
final readonly class ReimbursementRequest
{
    /**
     * @param  PublicId  $id  The request's id.
     * @param  Reference  $instructor  The instructor who asked.
     * @param  Reference  $event  The class it is for, by its title.
     * @param  Money  $amount  What was asked, above nothing.
     * @param  string  $description  What it was for, in the instructor's words.
     * @param  list<ReimbursementReceipt>  $receipts  The pictures of the receipt, one to three, in the order sent.
     * @param  ReimbursementRequestState  $state  Waiting, approved, declined, withdrawn, or voided where its approval was voided.
     * @param  \DateTimeInterface  $createdAt  When it was asked.
     * @param  ?\DateTimeInterface  $endedAt  When it was approved, declined or withdrawn; null while it waits.
     * @param  ?string  $reason  The treasurer's reason: of a decline, of approving an amount other than was asked, or of a void where it is voided; null where none was given.
     * @param  ?Money  $approvedAmount  What was approved; null but for one approved or voided.
     * @param  ?PublicId  $earning  The line of the instructor's pay the approval wrote, of the type `reimbursement`; null but for one approved or voided.
     * @param  ?Reference  $endedByIntegrationKey  The integration key that approved or declined it, where a key did; null otherwise.
     */
    public function __construct(
        public PublicId $id,
        #[References('person')] public Reference $instructor,
        #[References('event')] public Reference $event,
        public Money $amount,
        public string $description,
        public array $receipts,
        public ReimbursementRequestState $state,
        public \DateTimeInterface $createdAt,
        public ?\DateTimeInterface $endedAt,
        public ?string $reason,
        public ?Money $approvedAmount,
        public ?PublicId $earning,
        #[References('integrationKey')] public ?Reference $endedByIntegrationKey,
    ) {}
}
