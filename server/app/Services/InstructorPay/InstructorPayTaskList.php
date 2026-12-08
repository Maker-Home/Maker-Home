<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\InstructorPay\InstructorEarningStatus;
use App\Enums\Tasks\TaskRecordType;
use App\Models\Events\Event;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorEarningApproval;
use App\Models\InstructorPay\ReimbursementRequest;
use App\Models\People\Person;
use App\Services\Events\EventRules;
use App\Support\PublicId;
use App\Support\Tasks\InstructorEarningFacts;
use App\Support\Tasks\ReimbursementRequestFacts;
use App\Support\Tasks\TaskFact;

/**
 * The treasurer's task list of instructor pay (docs/design.md INS-5, INS-6, QUE-2, QUE-3): each line of
 * earnings that waits for approval, since it was added; and each approved line on no payment that stands
 * whose amount is not nothing, since it was approved; and each reimbursement request that waits, since it was
 * made (INS-10). A line is one item, about its instructor, with its class, its amount and its status. A line
 * leaves by itself when it is approved, where it is of nothing, and when it is paid; a request leaves when it
 * is approved, declined or withdrawn. Nothing is stored to say anything is in the task list. Its items are
 * read in a fixed number of statements and its count in two.
 */
final readonly class InstructorPayTaskList implements TaskListReader
{
    /**
     * @param  InstructorEarningReader  $reader  The lines that wait and the lines owed.
     * @param  PayArrangementTables  $tables  Whether the tables are there yet.
     * @param  EventRules  $rules  What each class is called.
     * @param  ReimbursementRequestReader  $requests  The reimbursement requests that wait.
     */
    public function __construct(
        private InstructorEarningReader $reader,
        private PayArrangementTables $tables,
        private EventRules $rules,
        private ReimbursementRequestReader $requests,
    ) {}

    /**
     * Every line that waits or is owed and every request that waits, the oldest first.
     *
     * @return list<TaskFact>
     */
    #[\Override]
    public function items(): array
    {
        if (! $this->tables->earningsAreThere()) {
            return [];
        }
        $facts = [...$this->factsOf(array_values($this->reader->waitingOrOwed()->get()->all())), ...$this->requestFactsOf(array_values($this->requests->waiting()->get()->all()))];
        usort($facts, static fn (TaskFact $one, TaskFact $other): int => $one->since <=> $other->since);

        return $facts;
    }

    /**
     * How many lines wait or are owed, and how many requests wait.
     */
    #[\Override]
    public function count(): int
    {
        return $this->tables->earningsAreThere() ? $this->reader->waitingOrOwed()->reorder()->count() + $this->requests->waiting()->reorder()->count() : 0;
    }

    /**
     * One line, while it waits or is owed, or one request, while it waits.
     *
     * @param  PublicId  $recordId  The line's or the request's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskFact
    {
        if (! $this->tables->earningsAreThere()) {
            return null;
        }
        $line = $this->reader->waitingOrOwed()->where('public_id', $recordId->value)->first();
        if ($line instanceof InstructorEarning) {
            return $this->factsOf([$line])[0] ?? null;
        }
        $request = $this->requests->waiting()->where('public_id', $recordId->value)->first();

        return $request instanceof ReimbursementRequest ? ($this->requestFactsOf([$request])[0] ?? null) : null;
    }

    /**
     * The items of some requests that wait, each about its instructor since it was made, with its class, the
     * amount asked and what it was for.
     *
     * @param  list<ReimbursementRequest>  $requests  The requests.
     * @return list<TaskFact>
     */
    private function requestFactsOf(array $requests): array
    {
        if ($requests === []) {
            return [];
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (ReimbursementRequest $request): int => $request->person_id, $requests))))->get()->keyBy('id');
        $events = array_values(Event::query()->whereKey(array_values(array_unique(array_map(static fn (ReimbursementRequest $request): int => $request->event_id, $requests))))->get()->all());
        $eventIds = [];
        foreach ($events as $event) {
            $eventIds[$event->id] = $event->publicId();
        }
        $titles = [];
        foreach ($this->rules->of($events) as $key => $set) {
            $titles[$key] = $set->title;
        }
        $facts = [];
        foreach ($requests as $request) {
            $person = $people->get($request->person_id);
            if (! $person instanceof Person || ! isset($eventIds[$request->event_id])) {
                continue;
            }
            $facts[] = new TaskFact(
                TaskRecordType::ReimbursementRequest,
                $request->publicId(),
                $person,
                $request->created_at,
                reimbursementRequest: new ReimbursementRequestFacts($eventIds[$request->event_id], $titles[$request->event_id] ?? '', $request->money(), $request->description),
            );
        }

        return $facts;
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
        $events = array_values(Event::query()->whereKey(array_values(array_unique(array_map(static fn (InstructorEarning $line): int => $line->event_id, $lines))))->get()->all());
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
            if (! $person instanceof Person || ! isset($eventIds[$line->event_id])) {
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
