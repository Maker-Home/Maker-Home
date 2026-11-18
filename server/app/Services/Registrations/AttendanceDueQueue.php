<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Queues\QueueReader;
use App\Enums\Queues\QueueRecordType;
use App\Models\Events\Event;
use App\Support\PublicId;
use App\Support\Queues\QueueFact;

/**
 * The events role's queue of attendance due (docs/design.md EVT-24, QUE-2, QUE-3): each event whose
 * attendance is due ({@see AttendanceDue}), about the event and no person, since the moment it came due.
 * It leaves by itself when its attendance is submitted or it is canceled; nothing is stored to say it is
 * in the queue, and nothing is submitted by it. Its items and its count are read in one statement each.
 */
final readonly class AttendanceDueQueue implements QueueReader
{
    /**
     * @param  AttendanceDue  $due  The events whose attendance is due.
     */
    public function __construct(private AttendanceDue $due) {}

    /**
     * Every event whose attendance is due, the one due longest first.
     *
     * @return list<QueueFact>
     */
    #[\Override]
    public function items(): array
    {
        return array_map($this->factOf(...), array_values($this->due->events()->get()->all()));
    }

    /**
     * How many events have their attendance due.
     */
    #[\Override]
    public function count(): int
    {
        return $this->due->events()->reorder()->count();
    }

    /**
     * One event, while its attendance is due.
     *
     * @param  PublicId  $recordId  The event's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?QueueFact
    {
        $event = $this->due->events()->where('events.public_id', $recordId->value)->first();

        return $event instanceof Event ? $this->factOf($event) : null;
    }

    /**
     * The item of one event.
     *
     * @param  Event  $event  The event, read by {@see AttendanceDue::events()}.
     */
    private function factOf(Event $event): QueueFact
    {
        return new QueueFact(QueueRecordType::Event, $event->publicId(), null, $this->due->dueAt($event));
    }
}
