<?php

declare(strict_types=1);

namespace App\Http\Resources\Reimbursements;

use App\Enums\Reimbursements\ReimbursementMethod;
use App\Enums\Reimbursements\ReimbursementRequestState;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Services\Reimbursements\ReimbursementReceipts;
use App\Support\Contract\AtMost;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A reimbursement request, as the API gives it (PAY-74 to PAY-78): the person who asked, the
 * session where it names one, the amount asked, what it was for, the way it is paid back and the pictures of its
 * receipt; where it stands, worked out from how it ended and whether its line or its credit is voided; and, once
 * it ended, when, the treasurer's reason, the amount approved and the line owed or the credit the approval wrote,
 * whether that line is paid, and whether the approval may be voided now.
 */
#[Example(['id' => 'Bs5kD8tL', 'description' => 'Router bits for the class kit.', 'method' => 'paidOut', 'state' => 'waiting', 'createdAt' => '2030-01-15T14:05:00Z', 'endedAt' => null, 'reason' => null, 'earning' => null, 'credit' => null, 'paid' => false, 'voidable' => false, 'personPayment' => null])]
final readonly class ReimbursementRequest
{
    /**
     * @param  PublicId  $id  The request's id.
     * @param  Reference  $person  The person who asked.
     * @param  ?Reference  $session  The session it was asked on, by its title; null for one that names no session.
     * @param  Money  $amount  What was asked, above nothing.
     * @param  string  $description  What it was for, in the person's words.
     * @param  ReimbursementMethod  $method  The way it is paid back: as approved once approved, and as the person asked before.
     * @param  list<ReimbursementReceipt>  $receipts  The pictures of the receipt, one to three, in the order sent.
     * @param  ReimbursementRequestState  $state  Waiting, approved, declined, withdrawn, or voided where its approval was voided.
     * @param  \DateTimeInterface  $createdAt  When it was asked.
     * @param  ?\DateTimeInterface  $endedAt  When it was approved, declined or withdrawn; null while it waits.
     * @param  ?string  $reason  The treasurer's reason: of a decline, of approving an amount other than was asked, or of a void where it is voided; null where none was given.
     * @param  ?Money  $approvedAmount  What was approved; null but for one approved or voided.
     * @param  ?PublicId  $earning  The line owed to the person the approval wrote, of the type `reimbursement`, for one approved paid out; null otherwise.
     * @param  ?PublicId  $credit  The credit the approval gave the person, for one approved as credit; null otherwise.
     * @param  bool  $paid  Whether its line is on a payment that stands; false for one not approved paid out. Derived.
     * @param  bool  $voidable  Whether it may be voided now: approved and not voided, its line not paid, or none of its credit spent or paid out. Derived.
     * @param  ?Reference  $endedByIntegrationKey  The integration key that approved or declined it, where a key did; null otherwise.
     * @param  ?PublicId  $personPayment  The payment that stands that paid its line, whose posting to the books is listed by its id (PAY-15); null while it is not paid. Derived.
     */
    public function __construct(
        public PublicId $id,
        #[References('person')] public Reference $person,
        #[References('session')] public ?Reference $session,
        public Money $amount,
        public string $description,
        public ReimbursementMethod $method,
        #[AtMost(ReimbursementReceipts::MOST)] public array $receipts,
        public ReimbursementRequestState $state,
        public \DateTimeInterface $createdAt,
        public ?\DateTimeInterface $endedAt,
        public ?string $reason,
        public ?Money $approvedAmount,
        public ?PublicId $earning,
        public ?PublicId $credit,
        #[Derived] public bool $paid,
        #[Derived] public bool $voidable,
        #[References('integrationKey')] public ?Reference $endedByIntegrationKey,
        #[Derived] public ?PublicId $personPayment = null,
    ) {}
}
