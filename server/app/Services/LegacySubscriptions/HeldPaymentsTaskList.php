<?php

declare(strict_types=1);

namespace App\Services\LegacySubscriptions;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\Tasks\TaskRecordType;
use App\Models\LegacySubscriptions\HeldPayment;
use App\Support\PublicId;
use App\Support\Tasks\TaskDetails;
use Illuminate\Database\Eloquent\Builder;

/**
 * The payments held for no member, in the treasurer's task list of unmatched payments (docs/design.md PAY-55,
 * QUE-2, QUE-3): each payment a payment company took for a subscription it runs itself that matched nobody
 * here, since it was taken, until it is assigned or given back. Nothing is stored to say a payment is in
 * it: a held payment that is neither assigned nor given back is.
 */
final readonly class HeldPaymentsTaskList implements TaskListReader
{
    /**
     * Every payment held.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        return array_values(array_map(self::getTaskDetails(...), $this->held()->orderBy('id')->get()->all()));
    }

    /**
     * How many payments are held.
     */
    #[\Override]
    public function count(): int
    {
        return $this->held()->count();
    }

    /**
     * One payment, while it is held.
     *
     * @param  PublicId  $recordId  The held payment's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        $held = $this->held()->where('public_id', $recordId->value)->first();

        return $held === null ? null : self::getTaskDetails($held);
    }

    /**
     * The payments neither assigned nor given back.
     *
     * @return Builder<HeldPayment>
     */
    private function held(): Builder
    {
        return HeldPayment::query()->whereNull('assigned_payment_id')->whereNull('given_back_at');
    }

    /**
     * The item of a held payment: about no person, since it matched none.
     *
     * @param  HeldPayment  $held  The held payment.
     */
    private static function getTaskDetails(HeldPayment $held): TaskDetails
    {
        return new TaskDetails(TaskRecordType::HeldPayment, $held->publicId(), null, $held->received_at);
    }
}
