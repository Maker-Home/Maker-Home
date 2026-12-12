<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\Tasks\TaskRecordType;
use App\Models\Events\Event;
use App\Support\PublicId;
use App\Support\Tasks\TaskDetails;

/**
 * The events role's task list of attendance due (docs/design.md EVT-24, QUE-2, QUE-3): each event whose
 * attendance is due ({@see AttendanceDue}), about the event and no person, since the moment it came due.
 * It leaves by itself when its attendance is submitted or it is canceled; nothing is stored to say it is
 * in the task list, and nothing is submitted by it. Its items and its count are read in one statement each.
 */
final readonly class AttendanceDueTaskList implements TaskListReader
{
    /**
     * @param  AttendanceDue  $due  The events whose attendance is due.
     */
    public function __construct(private AttendanceDue $due) {}

    /**
     * Every event whose attendance is due, the one due longest first.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        return array_map($this->getTaskDetails(...), array_values($this->due->events()->get()->all()));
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
    public function find(PublicId $recordId): ?TaskDetails
    {
        $event = $this->due->events()->where('events.public_id', $recordId->value)->first();

        return $event instanceof Event ? $this->getTaskDetails($event) : null;
    }

    /**
     * The item of one event.
     *
     * @param  Event  $event  The event, read by {@see AttendanceDue::events()}.
     */
    private function getTaskDetails(Event $event): TaskDetails
    {
        return new TaskDetails(TaskRecordType::Event, $event->publicId(), null, $this->due->dueAt($event));
    }
}
