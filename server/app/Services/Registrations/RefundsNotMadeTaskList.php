<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\Tasks\TaskRecordType;
use App\Models\Ledger\Payment;
use App\Models\People\Person;
use App\Support\PublicId;
use App\Support\Tasks\RefundNotMadeDetails;
use App\Support\Tasks\TaskDetails;

/**
 * The payments whose refund for a canceled session was not made, in the treasurer's task list of payments with
 * no member (docs/design.md EVT-8, QUE-2, QUE-3): each about its payer, since the session was canceled or its
 * refund failed, until the money is given back, recorded as given back outside, or the line voided into
 * credit. Nothing is stored to say a payment is in it: {@see RefundsNotMade} works it out from the rows.
 */
final readonly class RefundsNotMadeTaskList implements TaskListReader
{
    /**
     * @param  RefundsNotMade  $refunds  Which payments are owed back, and what.
     */
    public function __construct(private RefundsNotMade $refunds) {}

    /**
     * Every payment whose refund was not made.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        return $this->getDetails($this->refunds->payments());
    }

    /**
     * How many payments' refunds were not made.
     */
    #[\Override]
    public function count(): int
    {
        return count($this->refunds->payments());
    }

    /**
     * One payment, while its refund is not made.
     *
     * @param  PublicId  $recordId  The payment's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        return $this->getDetails($this->refunds->payments($recordId))[0] ?? null;
    }

    /**
     * The items of some payments.
     *
     * @param  list<array{payment: Payment, details: RefundNotMadeDetails, since: \DateTimeImmutable}>  $owed  The payments, with what is owed back of each.
     * @return list<TaskDetails>
     */
    private function getDetails(array $owed): array
    {
        $payers = Person::query()->whereIn('id', array_map(static fn (array $each): int => $each['payment']->payer_person_id, $owed))->get()->keyBy('id');
        $items = [];
        foreach ($owed as $each) {
            $items[] = new TaskDetails(TaskRecordType::Payment, $each['payment']->publicId(), $payers->get($each['payment']->payer_person_id), $each['since'], refundNotMade: $each['details']);
        }

        return $items;
    }
}
