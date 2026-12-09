<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\InstructorPay\InstructorEarningStatus;
use App\Enums\InstructorPay\InstructorEarningType;
use App\Enums\Tasks\TaskRecordType;
use App\Models\Events\Event;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorEarningApproval;
use App\Models\People\Person;
use App\Services\Events\EventRules;
use App\Support\PublicId;
use App\Support\Tasks\InstructorEarningFacts;
use App\Support\Tasks\TaskFact;
use Illuminate\Database\Eloquent\Builder;

/**
 * The treasurer's task list of instructor pay (docs/design.md INS-5, INS-6, QUE-2, QUE-3): each line of
 * earnings that waits for approval, since it was added; and each approved line on no payment that stands
 * whose amount is not nothing, since it was approved. A reimbursement line is the list Reimbursements' and not
 * this one's (PAY-76). A line is one item, about its instructor, with its class, its amount and its status. A
 * line leaves by itself when it is approved, where it is of nothing, and when it is paid. Nothing is stored to
 * say anything is in the task list. Its items are read in a fixed number of statements and its count in one.
 */
final readonly class InstructorPayTaskList implements TaskListReader
{
    /**
     * @param  InstructorEarningReader  $reader  The lines that wait and the lines owed.
     * @param  PayArrangementTables  $tables  Whether the tables are there yet.
     * @param  EventRules  $rules  What each class is called.
     */
    public function __construct(
        private InstructorEarningReader $reader,
        private PayArrangementTables $tables,
        private EventRules $rules,
    ) {}

    /**
     * Every line of pay that waits or is owed, the oldest first.
     *
     * @return list<TaskFact>
     */
    #[\Override]
    public function items(): array
    {
        if (! $this->tables->earningsAreThere()) {
            return [];
        }
        $facts = $this->factsOf(array_values($this->ofPay()->get()->all()));
        usort($facts, static fn (TaskFact $one, TaskFact $other): int => $one->since <=> $other->since);

        return $facts;
    }

    /**
     * How many lines of pay wait or are owed.
     */
    #[\Override]
    public function count(): int
    {
        return $this->tables->earningsAreThere() ? $this->ofPay()->reorder()->count() : 0;
    }

    /**
     * One line of pay, while it waits or is owed.
     *
     * @param  PublicId  $recordId  The line's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskFact
    {
        if (! $this->tables->earningsAreThere()) {
            return null;
        }
        $line = $this->ofPay()->where('public_id', $recordId->value)->first();

        return $line instanceof InstructorEarning ? ($this->factsOf([$line])[0] ?? null) : null;
    }

    /**
     * The lines that wait or are owed, but reimbursement lines, which the list Reimbursements holds.
     *
     * @return Builder<InstructorEarning>
     */
    private function ofPay(): Builder
    {
        return $this->reader->waitingOrOwed()->where('type', '<>', InstructorEarningType::Reimbursement->value);
    }

    /**
     * The items of some lines, each about its instructor, with its class, its amount and its status.
     *
     * @param  list<InstructorEarning>  $lines  The lines, each waiting or owed.
     * @return list<TaskFact>
     */
    private function factsOf(array $lines): array
    {
        if ($lines === []) {
            return [];
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (InstructorEarning $line): int => $line->person_id, $lines))))->get()->keyBy('id');
        $events = array_values(Event::query()->whereKey(array_values(array_unique(array_filter(array_map(static fn (InstructorEarning $line): ?int => $line->event_id, $lines), static fn (?int $key): bool => $key !== null))))->get()->all());
        $eventIds = [];
        foreach ($events as $event) {
            $eventIds[$event->id] = $event->publicId();
        }
        $titles = [];
        foreach ($this->rules->of($events) as $key => $set) {
            $titles[$key] = $set->title;
        }
        $keys = array_map(static fn (InstructorEarning $line): int => $line->id, $lines);
        $approvedAt = [];
        foreach (InstructorEarningApproval::query()->whereIn('instructor_earning_id', $keys)->get()->all() as $approval) {
            $approvedAt[$approval->instructor_earning_id] = $approval->created_at;
        }
        $facts = [];
        foreach ($lines as $line) {
            $person = $people->get($line->person_id);
            if (! $person instanceof Person || $line->event_id === null || ! isset($eventIds[$line->event_id])) {
                continue;
            }
            // Since what holds it: its adding while it waits, its approval while it is owed.
            $approved = $approvedAt[$line->id] ?? null;
            $status = $approved === null ? InstructorEarningStatus::Waiting : InstructorEarningStatus::Approved;
            $since = $approved ?? $line->created_at;
            $facts[] = new TaskFact(
                TaskRecordType::InstructorEarning,
                $line->publicId(),
                $person,
                $since,
                instructorEarning: new InstructorEarningFacts($eventIds[$line->event_id], $titles[$line->event_id] ?? '', $line->money(), $status),
            );
        }

        return $facts;
    }
}
