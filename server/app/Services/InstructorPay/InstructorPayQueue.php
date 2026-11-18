<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\Queues\QueueReader;
use App\Enums\Queues\QueueRecordType;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\People\Person;
use App\Support\PublicId;
use App\Support\Queues\QueueFact;

/**
 * The treasurer's queue of instructor pay (docs/design.md INS-5, QUE-2, QUE-3): each line of earnings that
 * waits for approval, about its instructor, since it was added. It leaves by itself when the line is
 * approved; nothing is stored to say it is in the queue. Its items are read in two statements and its
 * count in one.
 */
final readonly class InstructorPayQueue implements QueueReader
{
    /**
     * @param  InstructorEarningReader  $reader  The lines that wait.
     * @param  PayArrangementTables  $tables  Whether the tables are there yet.
     */
    public function __construct(
        private InstructorEarningReader $reader,
        private PayArrangementTables $tables,
    ) {}

    /**
     * Every line that waits, the oldest first.
     *
     * @return list<QueueFact>
     */
    #[\Override]
    public function items(): array
    {
        if (! $this->tables->earningsAreThere()) {
            return [];
        }

        return $this->factsOf(array_values($this->reader->waiting()->get()->all()));
    }

    /**
     * How many lines wait.
     */
    #[\Override]
    public function count(): int
    {
        return $this->tables->earningsAreThere() ? $this->reader->waiting()->reorder()->count() : 0;
    }

    /**
     * One line, while it waits.
     *
     * @param  PublicId  $recordId  The line's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?QueueFact
    {
        if (! $this->tables->earningsAreThere()) {
            return null;
        }
        $line = $this->reader->waiting()->where('public_id', $recordId->value)->first();

        return $line instanceof InstructorEarning ? ($this->factsOf([$line])[0] ?? null) : null;
    }

    /**
     * The items of some lines, each about its instructor.
     *
     * @param  list<InstructorEarning>  $lines  The lines.
     * @return list<QueueFact>
     */
    private function factsOf(array $lines): array
    {
        if ($lines === []) {
            return [];
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (InstructorEarning $line): int => $line->person_id, $lines))))->get()->keyBy('id');
        $facts = [];
        foreach ($lines as $line) {
            $person = $people->get($line->person_id);
            if ($person instanceof Person) {
                $facts[] = new QueueFact(QueueRecordType::InstructorEarning, $line->publicId(), $person, $line->created_at);
            }
        }

        return $facts;
    }
}
