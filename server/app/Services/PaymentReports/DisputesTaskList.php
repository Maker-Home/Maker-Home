<?php

declare(strict_types=1);

namespace App\Services\PaymentReports;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\Tasks\TaskRecordType;
use App\Models\PaymentReports\Dispute;
use App\Models\People\Person;
use App\Support\PublicId;
use App\Support\Tasks\TaskDetails;

/**
 * The treasurer's task list of disputes (docs/design.md PAY-11, QUE-2): each dispute while its newest report
 * says it is opened and not decided, about its payer, since it was first recorded. A dispute decided, won or
 * lost, leaves the task list by itself; nothing is stored to say it is in it.
 */
final readonly class DisputesTaskList implements TaskListReader
{
    /**
     * @param  Disputes  $disputes  Which disputes are open.
     */
    public function __construct(private Disputes $disputes) {}

    /**
     * Every open dispute.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        return $this->getDetails(array_values($this->disputes->open()->orderBy('id')->get()->all()));
    }

    /**
     * How many disputes are open.
     */
    #[\Override]
    public function count(): int
    {
        return $this->disputes->open()->count();
    }

    /**
     * One dispute, while it is open.
     *
     * @param  PublicId  $recordId  The dispute's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        return $this->getDetails(array_values($this->disputes->open()->where('public_id', $recordId->value)->get()->all()))[0] ?? null;
    }

    /**
     * The items of some disputes.
     *
     * @param  list<Dispute>  $disputes  The disputes.
     * @return list<TaskDetails>
     */
    private function getDetails(array $disputes): array
    {
        $items = [];
        foreach ($disputes as $dispute) {
            $items[] = new TaskDetails(TaskRecordType::Dispute, $dispute->publicId(), Person::query()->whereKey($dispute->personKey())->first(), $dispute->created_at);
        }

        return $items;
    }
}
