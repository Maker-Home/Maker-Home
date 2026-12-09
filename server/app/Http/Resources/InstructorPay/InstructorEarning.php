<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Enums\InstructorPay\InstructorEarningStatus;
use App\Enums\InstructorPay\InstructorEarningType;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A line of what one person earned for one class, or is owed back, as the API gives it (docs/design.md INS-4, INS-5):
 * a `pay` line worked out when the class's attendance was submitted, a `correction` that names the line
 * it corrects and says why, or a `reimbursement`, money paid back against a receipt and not pay, written by
 * the approval of a reimbursement request paid out, for one person, naming a class only where the request does, or by its void, which names the line it voids and says why
 * (PAY-76, PAY-77). Lines are only ever added, so what an instructor is owed for a class is the
 * total of their lines. Its status is worked out from the treasurer's approval and the payments it is on.
 */
final readonly class InstructorEarning
{
    /**
     * @param  PublicId  $id  The line's id.
     * @param  Reference  $instructor  Whom it is for.
     * @param  ?Reference  $event  The class it is for, by its title, a class's from its course; null only for a reimbursement whose request names no class.
     * @param  ?Reference  $reimbursementRequest  The reimbursement request whose approval wrote it, by what it was for; null for any other line.
     * @param  InstructorEarningType  $type  A `pay` line, a `correction`, or a `reimbursement`.
     * @param  Money  $amount  How much, with its sign: a correction may be below nothing.
     * @param  ?PublicId  $corrects  The line a correction corrects, or a void of a reimbursement voids; null for a `pay` line and the line a reimbursement's approval wrote.
     * @param  ?string  $reason  Why a correction was made, or a reimbursement voided; null for a `pay` line and the line a reimbursement's approval wrote.
     * @param  ?Reference  $madeByIntegrationKey  The integration key that made a correction or a reimbursement line, where a key did; null otherwise.
     * @param  ?EarningFacts  $facts  What the system worked it out from; null for a correction the treasurer made by hand.
     * @param  InstructorEarningStatus  $status  Whether it waits for the treasurer's approval, is approved and owed, or is paid.
     * @param  ?Reference  $approvedByIntegrationKey  The integration key that approved it, where a key did; null otherwise.
     * @param  ?EarningPayment  $payment  The payment it is on, while it is paid; null otherwise.
     */
    public function __construct(
        public PublicId $id,
        #[References('person')] public Reference $instructor,
        #[References('event')] public ?Reference $event,
        #[References('reimbursementRequest')] public ?Reference $reimbursementRequest,
        public InstructorEarningType $type,
        public Money $amount,
        public ?PublicId $corrects,
        public ?string $reason,
        #[References('integrationKey')] public ?Reference $madeByIntegrationKey,
        public ?EarningFacts $facts,
        public InstructorEarningStatus $status,
        #[References('integrationKey')] public ?Reference $approvedByIntegrationKey,
        public ?EarningPayment $payment,
    ) {}
}
