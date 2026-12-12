<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\Tasks\TaskRecordType;
use App\Models\Ledger\Payment;
use App\Models\People\Person;
use App\Support\PublicId;
use App\Support\Tasks\TaskDetails;

/**
 * The payments kept as credit awaiting a decision, in the treasurer's task list of payments with no member
 * (docs/design.md PAY-24, PAY-41, QUE-2, QUE-3): each payment that could not be applied as it was ordered,
 * about its payer, since it was recorded, until it is refunded or its credit released, and never while
 * refunds under way hold all that awaits of it. Nothing is stored to say a payment is in it: {@see LedgerReader::paymentsAwaitingDecision()} works it out from the rows.
 */
final readonly class PaymentsAwaitingDecision implements TaskListReader
{
    /**
     * @param  LedgerReader  $reader  Which payments await a decision.
     */
    public function __construct(private LedgerReader $reader) {}

    /**
     * Every payment awaiting a decision.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        return $this->getDetails(array_values($this->reader->paymentsAwaitingDecision()->get()->all()));
    }

    /**
     * How many payments await a decision.
     */
    #[\Override]
    public function count(): int
    {
        return $this->reader->paymentsAwaitingDecision()->count();
    }

    /**
     * One payment, while it awaits a decision.
     *
     * @param  PublicId  $recordId  The payment's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        return $this->getDetails(array_values($this->reader->paymentsAwaitingDecision()->where('public_id', $recordId->value)->get()->all()))[0] ?? null;
    }

    /**
     * The items of some payments.
     *
     * @param  list<Payment>  $payments  The payments.
     * @return list<TaskDetails>
     */
    private function getDetails(array $payments): array
    {
        $payers = Person::query()->whereIn('id', array_map(static fn (Payment $payment): int => $payment->payer_person_id, $payments))->get()->keyBy('id');
        $items = [];
        foreach ($payments as $payment) {
            $items[] = new TaskDetails(TaskRecordType::Payment, $payment->publicId(), $payers->get($payment->payer_person_id), $payment->created_at);
        }

        return $items;
    }
}
