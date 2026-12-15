<?php

declare(strict_types=1);

namespace App\Services\SessionChangeRequests;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\Tasks\TaskRecordType;
use App\Models\People\Person;
use App\Models\SessionChangeRequests\SessionChangeRequest;
use App\Support\PublicId;
use App\Support\Tasks\TaskDetails;

/**
 * The events role's task list of requests from instructors (docs/design.md EVT-11, QUE-2, QUE-3): each request
 * to move or cancel a class while it waits, about the instructor who asked, since it was made. It leaves
 * by itself when it is approved, declined or withdrawn; nothing is stored to say it is in the task list.
 */
final readonly class InstructorRequestsTaskList implements TaskListReader
{
    /**
     * @param  SessionChangeRequestReader  $reader  The requests waiting.
     */
    public function __construct(private SessionChangeRequestReader $reader) {}

    /**
     * Every request waiting.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        return $this->getDetails(array_values($this->reader->pending()->get()->all()));
    }

    /**
     * How many requests wait.
     */
    #[\Override]
    public function count(): int
    {
        return $this->reader->pending()->count();
    }

    /**
     * One request, while it waits.
     *
     * @param  PublicId  $recordId  The request's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        return $this->getDetails(array_values($this->reader->pending()->where('public_id', $recordId->value)->get()->all()))[0] ?? null;
    }

    /**
     * The items of some requests, with who asked each read in one statement.
     *
     * @param  list<SessionChangeRequest>  $requests  The requests.
     * @return list<TaskDetails>
     */
    private function getDetails(array $requests): array
    {
        if ($requests === []) {
            return [];
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (SessionChangeRequest $request): int => $request->requested_by_person_id, $requests))))->get()->keyBy('id');
        $items = [];
        foreach ($requests as $request) {
            $person = $people->get($request->requested_by_person_id);
            $items[] = new TaskDetails(TaskRecordType::SessionChangeRequest, $request->publicId(), $person instanceof Person ? $person : null, $request->created_at->toDateTimeImmutable());
        }

        return $items;
    }
}
