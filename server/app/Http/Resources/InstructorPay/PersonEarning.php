<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Enums\InstructorPay\PersonEarningState;
use App\Enums\InstructorPay\PersonEarningType;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A line of what one person earned for one session, or is owed back, as the API gives it (INS-4, INS-5):
 * a `pay` line worked out when the session's attendance was submitted, a `correction` that names the line
 * it corrects and says why, or a `reimbursement`, money paid back against a receipt and not pay, written by
 * the approval of a reimbursement request paid out, for one person, naming a session only where the request does, or by its void, which names the line it voids and says why
 * (PAY-76, PAY-77). Lines are only ever added, so what an instructor is owed for a session is the
 * total of their lines. Its status is worked out from the treasurer's approval and the payments it is on.
 */
#[Example(['id' => 'Bs5kD8tL', 'type' => 'pay', 'corrects' => null, 'reason' => null, 'state' => 'approved'])]
final readonly class PersonEarning
{
    /**
     * @param  PublicId  $id  The line's id.
     * @param  Reference  $person  Whom it is for.
     * @param  ?Reference  $session  The session it is for, by its title, its program's; null only for a reimbursement whose request names no session.
     * @param  ?Reference  $reimbursementRequest  The reimbursement request whose approval wrote it, by what it was for; null for any other line.
     * @param  PersonEarningType  $type  A `pay` line, a `correction`, or a `reimbursement`.
     * @param  Money  $amount  How much, with its sign: a correction may be below nothing.
     * @param  ?PublicId  $corrects  The line a correction corrects, or a void of a reimbursement voids; null for a `pay` line and the line a reimbursement's approval wrote.
     * @param  ?string  $reason  Why a correction was made, or a reimbursement voided; null for a `pay` line and the line a reimbursement's approval wrote.
     * @param  ?Reference  $madeByIntegrationKey  The integration key that made a correction or a reimbursement line, where a key did; null otherwise.
     * @param  ?EarningDetails  $details  What the system worked it out from; null for a correction the treasurer made by hand.
     * @param  PersonEarningState  $state  Whether it waits for the treasurer's approval, is approved and owed, or is paid.
     * @param  ?Reference  $approvedByIntegrationKey  The integration key that approved it, where a key did; null otherwise.
     * @param  ?EarningPayment  $payment  The payment it is on, while it is paid; null otherwise.
     */
    public function __construct(
        public PublicId $id,
        #[References('person')] public Reference $person,
        #[References('session')] public ?Reference $session,
        #[References('reimbursementRequest')] public ?Reference $reimbursementRequest,
        public PersonEarningType $type,
        public Money $amount,
        public ?PublicId $corrects,
        public ?string $reason,
        #[References('integrationKey')] public ?Reference $madeByIntegrationKey,
        public ?EarningDetails $details,
        public PersonEarningState $state,
        #[References('integrationKey')] public ?Reference $approvedByIntegrationKey,
        public ?EarningPayment $payment,
    ) {}
}
