<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\Queues\QueueReader;
use App\Enums\InstructorPay\InstructorEarningStatus;
use App\Enums\Queues\QueueRecordType;
use App\Models\Events\Event;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorEarningApproval;
use App\Models\People\Person;
use App\Services\Events\EventRules;
use App\Support\PublicId;
use App\Support\Queues\InstructorEarningFacts;
use App\Support\Queues\QueueFact;

/**
 * The treasurer's queue of instructor pay (docs/design.md INS-5, INS-6, INS-7, QUE-2, QUE-3): each line of
 * earnings that waits for approval, since it was added; each approved line on no payment that stands whose
 * amount is not nothing, since it was approved; and each line whose instructor's question waits for an
 * answer, whatever its status, since it was asked where nothing else holds it. A line is one item however
 * many of these hold it, about its instructor, with its class, its amount, its status and whether it is
 * questioned. A line leaves by itself when it is approved, where it is of nothing, when it is paid, and
 * when its question is answered, once nothing else holds it; nothing is stored to say it is in the queue.
 * Its items are read in a fixed number of statements and its count in one.
 */
final readonly class InstructorPayQueue implements QueueReader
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
     * Every line that waits, is owed or is questioned, the oldest first.
     *
     * @return list<QueueFact>
     */
    #[\Override]
    public function items(): array
    {
        if (! $this->tables->earningsAreThere()) {
            return [];
        }

        return $this->factsOf(array_values($this->reader->waitingOrOwed()->get()->all()));
    }

    /**
     * How many lines wait, are owed or are questioned.
     */
    #[\Override]
    public function count(): int
    {
        return $this->tables->earningsAreThere() ? $this->reader->waitingOrOwed()->reorder()->count() : 0;
    }

    /**
     * One line, while it waits, is owed or is questioned.
     *
     * @param  PublicId  $recordId  The line's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?QueueFact
    {
        if (! $this->tables->earningsAreThere()) {
            return null;
        }
        $line = $this->reader->waitingOrOwed()->where('public_id', $recordId->value)->first();

        return $line instanceof InstructorEarning ? ($this->factsOf([$line])[0] ?? null) : null;
    }

    /**
     * The items of some lines, each about its instructor, with its class, its amount and its status.
     *
     * @param  list<InstructorEarning>  $lines  The lines, each waiting, owed or questioned.
     * @return list<QueueFact>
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
        $paid = $this->reader->paymentsOf($keys);
        $questions = $this->reader->openQuestionsOf($keys);
        $facts = [];
        foreach ($lines as $line) {
            $person = $people->get($line->person_id);
            if (! $person instanceof Person || ! isset($eventIds[$line->event_id])) {
                continue;
            }
            $approved = $approvedAt[$line->id] ?? null;
            $question = $questions[$line->id] ?? null;
            $status = match (true) {
                isset($paid[$line->id]) => InstructorEarningStatus::Paid,
                $approved !== null => InstructorEarningStatus::Approved,
                default => InstructorEarningStatus::Waiting,
            };
            // Since what first held it: its adding while it waits, its approval while it is owed, and its
            // question where nothing else holds it.
            $since = match (true) {
                $approved === null => $line->created_at,
                $status === InstructorEarningStatus::Approved && $line->amount !== 0 => $approved,
                default => $question->created_at ?? $approved,
            };
            $facts[] = new QueueFact(
                QueueRecordType::InstructorEarning,
                $line->publicId(),
                $person,
                $since,
                instructorEarning: new InstructorEarningFacts($eventIds[$line->event_id], $titles[$line->event_id] ?? '', $line->money(), $status, $question !== null),
            );
        }

        return $facts;
    }
}
