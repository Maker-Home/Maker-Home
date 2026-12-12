<?php

declare(strict_types=1);

namespace App\Services\Tasks;

use App\Contracts\NamedLock;
use App\Contracts\People\SuspensionRepository;
use App\Contracts\Tasks\PagedTaskListReader;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Models\Tasks\TaskAssignment;
use App\Models\Tasks\TaskNote;
use App\Models\Tasks\TaskResolution;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Permissions\RoleGrantReader;
use App\Support\ActedBy;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskInPath;
use App\Support\Tasks\TaskListInPath;
use App\Support\Tasks\TaskNoteView;
use App\Support\Tasks\TasksSummary;
use App\Support\Tasks\TaskState;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;

/**
 * The tasks of a task list with what people left on them (docs/design.md QUE-2, P6): the one place a task list's
 * tasks are listed, counted and found, assigned, resolved and noted.
 *
 * A task is what the task list's reader says now and is never stored; nobody ticks one off where its fact can
 * change. The task list's own records are the notes, the assignments and the resolutions, each kept by the
 * task list, the type of record the task's fact is about and the task's reference: the record's id, or on a
 * task list that counts repeats the fingerprint its occurrences share ({@see TaskDetails::reference()}). An
 * assignment counts only while both of these hold, read when the task is read: its task is in the task list and
 * was assigned since the task's fact began; and its assignee still holds one of the task list's roles and is not
 * suspended. So it falls away by itself when the task leaves and when its assignee can no longer work the
 * task list, and a task whose assignment does not count is unassigned for everyone. Nothing removes the row
 * but an unassignment. Two writes of one task at once meet at a lock named for the task, inside the
 * operation's transaction, which the check of either's `If-Match` takes too, so the second is refused as
 * changed since it was read.
 *
 * Only a task list declared resolvable, whose tasks have no fact that changes, takes a resolution: one record,
 * kept as written, that covers every occurrence of the task so far; the reader works out from it whether an
 * task is in the task list ({@see FaultGroups}).
 *
 * A caller is given only the tasks {@see VisibleTasks::itemsGiven()} says they may see (R106): the others
 * are in neither their list nor their count. The tasks are in the order their facts began, the oldest
 * first, or the newest first where asked, and paged by the shared pager. A reader that reads a page in the
 * database ({@see PagedTaskListReader}) gives its query, and that page alone is read where nothing else filters
 * the list and it is in its own order; any other list is the reader's whole answer, filtered here and held
 * whole. Assignments and notes are read for the tasks found: those of the page shown, and those of every
 * task only where the list is filtered by its assignee.
 */
final readonly class Tasks
{
    /** The filter of the tasks assigned to nobody. */
    public const string UNASSIGNED = 'none';

    /** How long a write of a task waits for another write of the same task, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a change runs in. Its default connection is asked at each call.
     * @param  NamedLock  $locks  Keeps two writes of one task apart.
     * @param  CursorPager  $pager  Pages the list.
     * @param  ClockInterface  $clock  The time now.
     * @param  RoleGrantReader  $roles  Whether an assignee holds one of the task list's roles.
     * @param  SuspensionRepository  $suspensions  Whether an assignee is suspended.
     * @param  KeyColumns  $keyColumns  The columns that keep who resolved a task.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private CursorPager $pager,
        private ClockInterface $clock,
        private RoleGrantReader $roles,
        private SuspensionRepository $suspensions,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * How many tasks the task list has now that a caller is given, and when the fact of the oldest of them
     * began, from one reading. Where every task is given and the reader reads a page in the database,
     * it is asked its count and its first task; any other reader is read whole, once.
     *
     * @param  TaskListInPath  $taskList  The task list.
     * @param  ?\Closure(list<TaskDetails>): list<TaskDetails>  $given  Of some tasks, those the caller is given; null for every task.
     */
    public function summary(TaskListInPath $taskList, ?\Closure $given = null): TasksSummary
    {
        $reader = $taskList->declaration->reader();
        if ($given === null && $reader instanceof PagedTaskListReader) {
            $count = $reader->count();
            $first = $count === 0 ? [] : $reader->getTasksFromRows(array_values($reader->getOrderedQuery()->limit(1)->get()->all()));

            return new TasksSummary($count, $first === [] ? null : $first[0]->since);
        }
        $details = $reader->list();
        if ($given !== null) {
            $details = $given($details);
        }
        $oldest = null;
        foreach ($details as $detail) {
            if ($oldest === null || $detail->since < $oldest) {
                $oldest = $detail->since;
            }
        }

        return new TasksSummary(count($details), $oldest);
    }

    /**
     * Every task of the task list now, the oldest first.
     *
     * @param  TaskListInPath  $taskList  The task list.
     * @return list<TaskDetails>
     */
    public function getDetails(TaskListInPath $taskList): array
    {
        $details = $taskList->declaration->reader()->list();
        usort($details, static fn (TaskDetails $one, TaskDetails $other): int => self::position($one) <=> self::position($other));

        return $details;
    }

    /**
     * A task of the task list by its id, while it is in the task list.
     *
     * @param  TaskListInPath  $taskList  The task list.
     * @param  string  $id  The id as a path gave it.
     */
    public function find(TaskListInPath $taskList, string $id): ?TaskInPath
    {
        $itemId = PublicId::fromText($id);
        if (! $itemId instanceof PublicId) {
            return null;
        }
        $detail = $taskList->declaration->reader()->find($itemId);

        return $detail === null ? null : new TaskInPath($taskList, $detail);
    }

    /**
     * One page of the task list's tasks a caller is given, the oldest first or the newest first.
     *
     * @param  TaskListInPath  $taskList  The task list.
     * @param  ?string  $assignee  Only the tasks assigned to the person of this id, or to nobody for {@see UNASSIGNED}; null for every task.
     * @param  bool  $newestFirst  Whether the newest come first.
     * @param  PageRequest  $page  The page asked for.
     * @param  ?\Closure(list<TaskDetails>): list<TaskDetails>  $given  Of some tasks, those the caller is given; null for every task.
     * @return Page<TaskState>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(TaskListInPath $taskList, ?string $assignee, bool $newestFirst, PageRequest $page, ?\Closure $given = null): Page|Refusal
    {
        $reader = $taskList->declaration->reader();
        if ($reader instanceof PagedTaskListReader && $given === null && $assignee === null && ! $newestFirst) {
            // The reader pages itself: one page is read in the database.
            /** @var EloquentBuilder<Model>|QueryBuilder $ordered The pager takes any model's query. */
            $ordered = $reader->getOrderedQuery();
            $paged = $this->pager->page($ordered, $page);
            if ($paged instanceof Refusal) {
                return $paged;
            }

            return $paged->withItems($this->states($taskList, $reader->getTasksFromRows($paged->items)));
        }
        // The whole task list as this caller is given it under the filter, in order, then the page.
        $details = $this->getDetails($taskList);
        if ($newestFirst) {
            $details = array_reverse($details);
        }
        if ($given !== null) {
            $details = $given($details);
        }
        if ($assignee !== null) {
            $counting = $this->countingAssignments($taskList, $details, $this->assignmentsOf($taskList, self::references($details)));
            $wanted = $assignee === self::UNASSIGNED ? null : Person::query()->where('public_id', $assignee)->value('id');
            $details = $assignee !== self::UNASSIGNED && $wanted === null ? [] : array_values(array_filter($details, static function (TaskDetails $detail) use ($counting, $wanted): bool {
                $assigned = $counting[self::itemKey($detail)] ?? null;

                return $wanted === null ? $assigned === null : $assigned?->person_id === (int) $wanted;
            }));
        }
        $sliced = $this->pager->slice($details, $page, self::cursorKey(...), boundTo: $newestFirst ? 'tasksNewestFirst' : 'tasks');
        if ($sliced instanceof Refusal) {
            return $sliced;
        }

        return $sliced->withItems($this->states($taskList, $sliced->items));
    }

    /**
     * One task with what people left on it.
     *
     * @param  TaskInPath  $item  The task.
     */
    public function state(TaskInPath $item): TaskState
    {
        return $this->states($item->taskList, [$item->detail])[0];
    }

    /**
     * Assign a task to a person who works the task list. Assigning it to the person it is assigned to again
     * changes nothing. Inside a transaction, joined to the caller's, with somebody known to be acting.
     *
     * @param  TaskInPath  $item  The task, in its task list now.
     * @param  Person  $assignee  Who it is assigned to.
     * @return TaskState|Refusal The task, assigned; a refusal with code `personDoesNotWorkTaskList` for a
     *                           person who holds none of the task list's roles, or is suspended.
     *
     * @throws \RuntimeException When another write of the task holds its lock past the wait.
     */
    public function assign(TaskInPath $item, Person $assignee): TaskState|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($item, $assignee): TaskState|Refusal {
            $this->lock($item);
            if ($this->working($item->taskList, [$assignee->id]) === []) {
                return self::personDoesNotWorkTaskList();
            }
            $assignment = $this->assignmentOf($item);
            if ($assignment !== null && $assignment->person_id === $assignee->id && $this->counts($item, $assignment)) {
                return $this->state($item);
            }
            $assignment ??= new TaskAssignment([
                'task_list_key' => $item->taskList->declaration->key,
                'record_type' => $item->detail->type,
                'record_reference' => $item->detail->reference(),
            ]);
            $assignment->fill(['person_id' => $assignee->id, 'assigned_at' => CarbonImmutable::instance($this->clock->now())]);
            $assignment->save();

            return $this->state($item);
        });
    }

    /**
     * Unassign a task, whoever it is assigned to. A task assigned to nobody is unassigned with nothing
     * changed. Inside a transaction, joined to the caller's, with somebody known to be acting.
     *
     * @param  TaskInPath  $item  The task, in its task list now.
     * @return TaskState The task, unassigned.
     *
     * @throws \RuntimeException When another write of the task holds its lock past the wait.
     */
    public function unassign(TaskInPath $item): TaskState
    {
        return $this->connections->connection()->transaction(function () use ($item): TaskState {
            $this->lock($item);
            $this->assignmentOf($item)?->delete();

            return $this->state($item);
        });
    }

    /**
     * Resolve a task of a task list whose tasks have no fact that changes: every occurrence so far is covered,
     * and the task leaves the task list until an occurrence after now makes it again. Inside a transaction,
     * joined to the caller's, with somebody known to be acting.
     *
     * @param  TaskInPath  $item  The task, in its task list now.
     * @param  ActedBy  $by  Who resolves it: a person, or a key that called alone.
     * @return true|Refusal A refusal with code `taskLeavesByFact` on a task list whose tasks leave when their fact changes.
     *
     * @throws \RuntimeException When another write of the task holds its lock past the wait.
     */
    public function resolve(TaskInPath $item, ActedBy $by): true|Refusal
    {
        if (! $item->taskList->declaration->resolvable) {
            return new Refusal(RefusalCode::TaskLeavesByFact, 'This task leaves the list when what it is about is dealt with. It cannot be resolved here.', 'Only a task of a list whose tasks have no fact that changes is resolved; this list\'s tasks leave when their fact changes.');
        }

        return $this->connections->connection()->transaction(function () use ($item, $by): true {
            $this->lock($item);
            new TaskResolution([
                'task_list_key' => $item->taskList->declaration->key,
                'record_type' => $item->detail->type,
                'record_reference' => $item->detail->reference(),
                ...$this->keyColumns->columns($by, 'task_resolutions', 'resolved'),
                'resolved_at' => CarbonImmutable::instance($this->clock->now()),
            ])->save();

            return true;
        });
    }

    /**
     * Add a person's note to a task. Inside a transaction, joined to the caller's, with somebody known
     * to be acting.
     *
     * @param  TaskInPath  $item  The task, in its task list now.
     * @param  Person  $person  Who wrote it.
     * @param  string  $text  What they wrote.
     * @return TaskState The task, with the note.
     */
    public function addNote(TaskInPath $item, Person $person, string $text): TaskState
    {
        return $this->connections->connection()->transaction(function () use ($item, $person, $text): TaskState {
            new TaskNote([
                'task_list_key' => $item->taskList->declaration->key,
                'record_type' => $item->detail->type,
                'record_reference' => $item->detail->reference(),
                'person_id' => $person->id,
                'text' => $text,
            ])->save();

            return $this->state($item);
        });
    }

    /**
     * The tasks with their assignments and notes, in the order given.
     *
     * @param  TaskListInPath  $taskList  Their task list.
     * @param  list<TaskDetails>  $details  The tasks.
     * @return list<TaskState>
     */
    private function states(TaskListInPath $taskList, array $details): array
    {
        if ($details === []) {
            return [];
        }
        $references = self::references($details);
        $assignments = $this->countingAssignments($taskList, $details, $this->assignmentsOf($taskList, $references));
        $notes = [];
        foreach (TaskNote::query()->where('task_list_key', $taskList->declaration->key->value)->whereIn('record_reference', $references)->orderBy('id')->get() as $note) {
            $notes[$note->record_type->value.':'.$note->record_reference][] = $note;
        }
        $personKeys = [
            ...array_map(static fn (TaskAssignment $assignment): int => $assignment->person_id, array_values($assignments)),
            ...array_map(static fn (TaskNote $note): int => $note->person_id, array_merge([], ...array_values($notes))),
        ];
        $people = Person::query()->whereKey(array_values(array_unique($personKeys)))->get()->keyBy('id');

        $states = [];
        foreach ($details as $detail) {
            $itemKey = self::itemKey($detail);
            $assignment = $assignments[$itemKey] ?? null;
            $assignee = $assignment === null ? null : $people->get($assignment->person_id);
            $views = [];
            foreach ($notes[$itemKey] ?? [] as $note) {
                $author = $people->get($note->person_id);
                if ($author instanceof Person) {
                    $views[] = new TaskNoteView($note->publicId(), $author, $note->created_at->toDateTimeImmutable(), $note->text);
                }
            }
            $states[] = new TaskState(
                $detail,
                $assignee instanceof Person ? $assignee : null,
                $assignee instanceof Person ? $assignment->assigned_at->toDateTimeImmutable() : null,
                $views,
            );
        }

        return $states;
    }

    /**
     * The assignment rows of a task list for some tasks.
     *
     * @param  TaskListInPath  $taskList  The task list.
     * @param  list<string>  $references  The tasks' references.
     * @return list<TaskAssignment>
     */
    private function assignmentsOf(TaskListInPath $taskList, array $references): array
    {
        if ($references === []) {
            return [];
        }

        return array_values(TaskAssignment::query()->where('task_list_key', $taskList->declaration->key->value)->whereIn('record_reference', $references)->get()->all());
    }

    /**
     * The references of some tasks, each once.
     *
     * @param  list<TaskDetails>  $details  The tasks.
     * @return list<string>
     */
    private static function references(array $details): array
    {
        return array_values(array_unique(array_map(static fn (TaskDetails $detail): string => $detail->reference(), $details)));
    }

    /**
     * Of some assignment rows, those that count for the tasks given, by the task's key.
     *
     * @param  TaskListInPath  $taskList  The task list.
     * @param  list<TaskDetails>  $details  The tasks.
     * @param  list<TaskAssignment>  $assignments  The assignment rows.
     * @return array<string, TaskAssignment>
     */
    private function countingAssignments(TaskListInPath $taskList, array $details, array $assignments): array
    {
        $since = [];
        foreach ($details as $detail) {
            $since[self::itemKey($detail)] = CarbonImmutable::instance($detail->since);
        }
        $timely = [];
        foreach ($assignments as $assignment) {
            $itemKey = $assignment->record_type->value.':'.$assignment->record_reference;
            $began = $since[$itemKey] ?? null;
            if ($began !== null && $assignment->assigned_at->greaterThanOrEqualTo($began)) {
                $timely[$itemKey] = $assignment;
            }
        }
        if ($timely === []) {
            return [];
        }
        $working = $this->working($taskList, array_values(array_unique(array_map(static fn (TaskAssignment $assignment): int => $assignment->person_id, $timely))));

        return array_filter($timely, static fn (TaskAssignment $assignment): bool => in_array($assignment->person_id, $working, true));
    }

    /**
     * Of some people, by their row keys, those who can work a task list now: they hold one of its roles whole
     * and are not suspended.
     *
     * @param  TaskListInPath  $taskList  The task list.
     * @param  list<int>  $people  The people's row keys.
     * @return list<int>
     */
    private function working(TaskListInPath $taskList, array $people): array
    {
        if ($people === [] || $taskList->roleKeys === []) {
            return [];
        }
        $holding = array_values(array_unique(array_map('intval', $this->roles->queryWholeGrants()->whereIn('person_id', $people)->whereIn('role_id', $taskList->roleKeys)->pluck('person_id')->all())));
        $suspended = $this->suspensions->listSuspendedAt($holding, CarbonImmutable::instance($this->clock->now())->toDateTimeImmutable());

        return array_values(array_diff($holding, $suspended));
    }

    /**
     * The assignment row of a task, counting or not.
     *
     * @param  TaskInPath  $item  The task.
     */
    private function assignmentOf(TaskInPath $item): ?TaskAssignment
    {
        return TaskAssignment::query()
            ->where('task_list_key', $item->taskList->declaration->key->value)
            ->where('record_type', $item->detail->type->value)
            ->where('record_reference', $item->detail->reference())
            ->first();
    }

    /**
     * Whether an assignment counts for a task as it holds now.
     *
     * @param  TaskInPath  $item  The task.
     * @param  TaskAssignment  $assignment  The assignment.
     */
    private function counts(TaskInPath $item, TaskAssignment $assignment): bool
    {
        return $this->countingAssignments($item->taskList, [$item->detail], [$assignment]) !== [];
    }

    /**
     * A task's key among its task list's assignments and notes: the type of its record and its reference.
     *
     * @param  TaskDetails  $detail  The task.
     */
    private static function itemKey(TaskDetails $detail): string
    {
        return $detail->type->value.':'.$detail->reference();
    }

    /**
     * A task's key in a cursor: the type of its record and its id within the task list.
     *
     * @param  TaskDetails  $detail  The task.
     */
    private static function cursorKey(TaskDetails $detail): string
    {
        return $detail->type->value.':'.$detail->itemId()->value;
    }

    /**
     * Take the task's lock until the transaction ends, as an assignment, an unassignment, a resolution and
     * the check of each one's `If-Match` take it.
     *
     * @param  TaskInPath  $item  The task.
     *
     * @throws \RuntimeException When another holder keeps it past the wait.
     */
    public function lock(TaskInPath $item): void
    {
        $name = 'tasks.task:'.$item->taskList->declaration->key->value.':'.$item->detail->type->value.':'.$item->detail->reference();
        if (! $this->locks->acquireForTransaction($name, self::LOCK_WAIT_SECONDS)) {
            throw new \RuntimeException('Another write of the task held its lock past the wait.');
        }
    }

    /**
     * A task's place in the order of the list: when its fact began, in UTC to the microsecond, then its
     * id.
     *
     * @param  TaskDetails  $detail  The task.
     * @return array{0: string, 1: string}
     */
    private static function position(TaskDetails $detail): array
    {
        return [CarbonImmutable::instance($detail->since)->utc()->format('Y-m-d\TH:i:s.u'), $detail->itemId()->value];
    }

    /**
     * The refusal of a person who does not work a task list, the same for an id of nobody (SEC-10).
     */
    public static function personDoesNotWorkTaskList(): Refusal
    {
        return new Refusal(RefusalCode::PersonDoesNotWorkTaskList, 'That person does not work this list. Choose someone who holds one of its roles.', 'personId names nobody who holds one of the roles the task list is given to and is not suspended.', ['personId' => 'Choose someone who works this list.']);
    }
}
