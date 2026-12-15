<?php

declare(strict_types=1);

namespace App\Services\Reimbursements;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\Reimbursements\ReimbursementRequestState;
use App\Enums\Tasks\TaskRecordType;
use App\Models\People\Person;
use App\Models\Reimbursements\ReimbursementRequest;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionRules;
use App\Support\PublicId;
use App\Support\Tasks\ReimbursementRequestDetails;
use App\Support\Tasks\TaskDetails;

/**
 * The treasurer's task list Reimbursements (docs/design.md PAY-76, QUE-2, QUE-3): each reimbursement request that
 * waits, since it was made; and each approved paid out whose line is owed, since it was approved. A request is
 * one item, about its person, with its class where it names one, the amount and what it was for. A request
 * leaves by itself when it is approved as credit, declined or withdrawn, and, approved paid out, when its line
 * is paid or voided. Nothing is stored to say anything is in the task list. Its items are read in a fixed number
 * of statements and its count in two.
 */
final readonly class ReimbursementsTaskList implements TaskListReader
{
    /**
     * @param  ReimbursementRequestReader  $reader  The requests that wait and those owed.
     * @param  SessionRules  $rules  What each class is called.
     */
    public function __construct(
        private ReimbursementRequestReader $reader,
        private SessionRules $rules,
    ) {}

    /**
     * Every request that waits or is owed, the oldest first.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        $details = $this->getDetails([...array_values($this->reader->waiting()->get()->all()), ...array_values($this->reader->owed()->get()->all())]);
        usort($details, static fn (TaskDetails $one, TaskDetails $other): int => $one->since <=> $other->since);

        return $details;
    }

    /**
     * How many requests wait or are owed.
     */
    #[\Override]
    public function count(): int
    {
        return $this->reader->waiting()->reorder()->count() + $this->reader->owed()->reorder()->count();
    }

    /**
     * One request, while it waits or is owed.
     *
     * @param  PublicId  $recordId  The request's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        $request = $this->reader->waiting()->where('public_id', $recordId->value)->first() ?? $this->reader->owed()->where('public_id', $recordId->value)->first();

        return $request instanceof ReimbursementRequest ? ($this->getDetails([$request])[0] ?? null) : null;
    }

    /**
     * The items of some requests, each about its person: one that waits since it was made, with the amount asked,
     * and one owed since it was approved, with the amount approved.
     *
     * @param  list<ReimbursementRequest>  $requests  The requests, each waiting or owed.
     * @return list<TaskDetails>
     */
    private function getDetails(array $requests): array
    {
        if ($requests === []) {
            return [];
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (ReimbursementRequest $request): int => $request->person_id, $requests))))->get()->keyBy('id');
        $sessions = array_values(Session::query()->whereKey(array_values(array_unique(array_filter(array_map(static fn (ReimbursementRequest $request): ?int => $request->session_id, $requests), static fn (?int $key): bool => $key !== null))))->get()->all());
        $sessionIds = [];
        foreach ($sessions as $session) {
            $sessionIds[$session->id] = $session->publicId();
        }
        $titles = [];
        foreach ($this->rules->of($sessions) as $key => $set) {
            $titles[$key] = $set->title;
        }
        $details = [];
        foreach ($requests as $request) {
            $person = $people->get($request->person_id);
            if (! $person instanceof Person) {
                continue;
            }
            $approved = $request->approvedMoney();
            $details[] = new TaskDetails(
                TaskRecordType::ReimbursementRequest,
                $request->publicId(),
                $person,
                $approved === null ? $request->created_at : ($request->ended_at ?? $request->created_at),
                reimbursementRequest: new ReimbursementRequestDetails(
                    $request->session_id === null ? null : ($sessionIds[$request->session_id] ?? null),
                    $request->session_id === null ? null : ($titles[$request->session_id] ?? ''),
                    $approved ?? $request->money(),
                    $request->description,
                    $approved === null ? ReimbursementRequestState::Waiting : ReimbursementRequestState::Approved,
                ),
            );
        }

        return $details;
    }
}
