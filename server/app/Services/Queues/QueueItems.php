<?php

declare(strict_types=1);

namespace App\Services\Queues;

use App\Contracts\NamedLock;
use App\Contracts\People\Suspensions;
use App\Contracts\Queues\PagedQueueReader;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Models\Queues\QueueItemAssignment;
use App\Models\Queues\QueueItemNote;
use App\Models\Queues\QueueItemResolution;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Permissions\RoleHoldings;
use App\Support\ActedBy;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\PublicId;
use App\Support\Queues\QueueFact;
use App\Support\Queues\QueueInPath;
use App\Support\Queues\QueueItemInPath;
use App\Support\Queues\QueueItemNoteView;
use App\Support\Queues\QueueItemsSummary;
use App\Support\Queues\QueueItemState;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;

/**
 * The items of a queue with what people left on them (docs/design.md QUE-2, P6): the one place a queue's
 * items are listed, counted and found, assigned, resolved and noted.
 *
 * An item is what the queue's reader says now and is never stored; nobody ticks one off where its fact can
 * change. The queue's own records are the notes, the assignments and the resolutions, each kept by the
 * queue, the type of record the item's fact is about and the item's reference: the record's id, or on a
 * queue that counts repeats the fingerprint its occurrences share ({@see QueueFact::reference()}). An
 * assignment counts only while both of these hold, read when the item is read: its item is in the queue and
 * was assigned since the item's fact began; and its assignee still holds one of the queue's roles and is not
 * suspended. So it falls away by itself when the item leaves and when its assignee can no longer work the
 * queue, and an item whose assignment does not count is unassigned for everyone. Nothing removes the row
 * but an unassignment. Two writes of one item at once meet at a lock named for the item, inside the
 * operation's transaction, which the check of either's `If-Match` takes too, so the second is refused as
 * changed since it was read.
 *
 * Only a queue declared resolvable, whose items have no fact that changes, takes a resolution: one record,
 * kept as written, that covers every occurrence of the item so far; the reader works out from it whether an
 * item is in the queue ({@see FaultGroups}).
 *
 * A caller is given only the items {@see QueueItemsGiven::itemsGiven()} says they may see (R106): the others
 * are in neither their list nor their count. The items are in the order their facts began, the oldest
 * first, or the newest first where asked, and paged by the shared pager. A reader that reads a page in the
 * database ({@see PagedQueueReader}) gives its query, and that page alone is read where nothing else filters
 * the list and it is in its own order; any other list is the reader's whole answer, filtered here and held
 * whole. Assignments and notes are read for the items found: those of the page shown, and those of every
 * item only where the list is filtered by its assignee.
 */
final readonly class QueueItems
{
    /** The filter of the items assigned to nobody. */
    public const string UNASSIGNED = 'none';

    /** How long a write of an item waits for another write of the same item, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a change runs in. Its default connection is asked at each call.
     * @param  NamedLock  $locks  Keeps two writes of one item apart.
     * @param  CursorPager  $pager  Pages the list.
     * @param  ClockInterface  $clock  The time now.
     * @param  RoleHoldings  $roles  Whether an assignee holds one of the queue's roles.
     * @param  Suspensions  $suspensions  Whether an assignee is suspended.
     * @param  KeyColumns  $keyColumns  The columns that keep who resolved an item.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private CursorPager $pager,
        private ClockInterface $clock,
        private RoleHoldings $roles,
        private Suspensions $suspensions,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * How many items the queue has now that a caller is given, and when the fact of the oldest of them
     * began, from one reading. Where every item is given and the reader reads a page in the database,
     * it is asked its count and its first item; any other reader is read whole, once.
     *
     * @param  QueueInPath  $queue  The queue.
     * @param  ?\Closure(list<QueueFact>): list<QueueFact>  $given  Of some items, those the caller is given; null for every item.
     */
    public function summary(QueueInPath $queue, ?\Closure $given = null): QueueItemsSummary
    {
        $reader = $queue->declaration->reader();
        if ($given === null && $reader instanceof PagedQueueReader) {
            $count = $reader->count();
            $first = $count === 0 ? [] : $reader->factsOf(array_values($reader->ordered()->limit(1)->get()->all()));

            return new QueueItemsSummary($count, $first === [] ? null : $first[0]->since);
        }
        $facts = $reader->items();
        if ($given !== null) {
            $facts = $given($facts);
        }
        $oldest = null;
        foreach ($facts as $fact) {
            if ($oldest === null || $fact->since < $oldest) {
                $oldest = $fact->since;
            }
        }

        return new QueueItemsSummary(count($facts), $oldest);
    }

    /**
     * Every item of the queue now, the oldest first.
     *
     * @param  QueueInPath  $queue  The queue.
     * @return list<QueueFact>
     */
    public function facts(QueueInPath $queue): array
    {
        $facts = $queue->declaration->reader()->items();
        usort($facts, static fn (QueueFact $one, QueueFact $other): int => self::position($one) <=> self::position($other));

        return $facts;
    }

    /**
     * An item of the queue by its id, while it is in the queue.
     *
     * @param  QueueInPath  $queue  The queue.
     * @param  string  $id  The id as a path gave it.
     */
    public function find(QueueInPath $queue, string $id): ?QueueItemInPath
    {
        $itemId = PublicId::fromText($id);
        if (! $itemId instanceof PublicId) {
            return null;
        }
        $fact = $queue->declaration->reader()->find($itemId);

        return $fact === null ? null : new QueueItemInPath($queue, $fact);
    }

    /**
     * One page of the queue's items a caller is given, the oldest first or the newest first.
     *
     * @param  QueueInPath  $queue  The queue.
     * @param  ?string  $assignee  Only the items assigned to the person of this id, or to nobody for {@see UNASSIGNED}; null for every item.
     * @param  bool  $newestFirst  Whether the newest come first.
     * @param  PageRequest  $page  The page asked for.
     * @param  ?\Closure(list<QueueFact>): list<QueueFact>  $given  Of some items, those the caller is given; null for every item.
     * @return Page<QueueItemState>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(QueueInPath $queue, ?string $assignee, bool $newestFirst, PageRequest $page, ?\Closure $given = null): Page|Refusal
    {
        $reader = $queue->declaration->reader();
        if ($reader instanceof PagedQueueReader && $given === null && $assignee === null && ! $newestFirst) {
            // The reader pages itself: one page is read in the database.
            /** @var EloquentBuilder<Model>|QueryBuilder $ordered The pager takes any model's query. */
            $ordered = $reader->ordered();
            $paged = $this->pager->page($ordered, $page);
            if ($paged instanceof Refusal) {
                return $paged;
            }

            return $paged->withItems($this->states($queue, $reader->factsOf($paged->items)));
        }
        // The whole queue as this caller is given it under the filter, in order, then the page.
        $facts = $this->facts($queue);
        if ($newestFirst) {
            $facts = array_reverse($facts);
        }
        if ($given !== null) {
            $facts = $given($facts);
        }
        if ($assignee !== null) {
            $counting = $this->countingAssignments($queue, $facts, $this->assignmentsOf($queue, self::references($facts)));
            $wanted = $assignee === self::UNASSIGNED ? null : Person::query()->where('public_id', $assignee)->value('id');
            $facts = $assignee !== self::UNASSIGNED && $wanted === null ? [] : array_values(array_filter($facts, static function (QueueFact $fact) use ($counting, $wanted): bool {
                $assigned = $counting[self::itemKey($fact)] ?? null;

                return $wanted === null ? $assigned === null : $assigned?->person_id === (int) $wanted;
            }));
        }
        $sliced = $this->pager->slice($facts, $page, self::cursorKey(...), boundTo: $newestFirst ? 'queueItemsNewestFirst' : 'queueItems');
        if ($sliced instanceof Refusal) {
            return $sliced;
        }

        return $sliced->withItems($this->states($queue, $sliced->items));
    }

    /**
     * One item with what people left on it.
     *
     * @param  QueueItemInPath  $item  The item.
     */
    public function state(QueueItemInPath $item): QueueItemState
    {
        return $this->states($item->queue, [$item->fact])[0];
    }

    /**
     * Assign an item to a person who works the queue. Assigning it to the person it is assigned to again
     * changes nothing. Inside a transaction, joined to the caller's, with somebody known to be acting.
     *
     * @param  QueueItemInPath  $item  The item, in its queue now.
     * @param  Person  $assignee  Who it is assigned to.
     * @return QueueItemState|Refusal The item, assigned; a refusal with code `personDoesNotWorkQueue` for a
     *                                person who holds none of the queue's roles, or is suspended.
     *
     * @throws \RuntimeException When another write of the item holds its lock past the wait.
     */
    public function assign(QueueItemInPath $item, Person $assignee): QueueItemState|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($item, $assignee): QueueItemState|Refusal {
            $this->lock($item);
            if ($this->working($item->queue, [$assignee->id]) === []) {
                return self::personDoesNotWorkQueue();
            }
            $assignment = $this->assignmentOf($item);
            if ($assignment !== null && $assignment->person_id === $assignee->id && $this->counts($item, $assignment)) {
                return $this->state($item);
            }
            $assignment ??= new QueueItemAssignment([
                'queue_key' => $item->queue->declaration->key,
                'record_type' => $item->fact->type,
                'record_reference' => $item->fact->reference(),
            ]);
            $assignment->fill(['person_id' => $assignee->id, 'assigned_at' => CarbonImmutable::instance($this->clock->now())]);
            $assignment->save();

            return $this->state($item);
        });
    }

    /**
     * Unassign an item, whoever it is assigned to. An item assigned to nobody is unassigned with nothing
     * changed. Inside a transaction, joined to the caller's, with somebody known to be acting.
     *
     * @param  QueueItemInPath  $item  The item, in its queue now.
     * @return QueueItemState The item, unassigned.
     *
     * @throws \RuntimeException When another write of the item holds its lock past the wait.
     */
    public function unassign(QueueItemInPath $item): QueueItemState
    {
        return $this->connections->connection()->transaction(function () use ($item): QueueItemState {
            $this->lock($item);
            $this->assignmentOf($item)?->delete();

            return $this->state($item);
        });
    }

    /**
     * Resolve an item of a queue whose items have no fact that changes: every occurrence so far is covered,
     * and the item leaves the queue until an occurrence after now makes it again. Inside a transaction,
     * joined to the caller's, with somebody known to be acting.
     *
     * @param  QueueItemInPath  $item  The item, in its queue now.
     * @param  ActedBy  $by  Who resolves it: a person, or a key that called alone.
     * @return true|Refusal A refusal with code `queueItemLeavesByFact` on a queue whose items leave when their fact changes.
     *
     * @throws \RuntimeException When another write of the item holds its lock past the wait.
     */
    public function resolve(QueueItemInPath $item, ActedBy $by): true|Refusal
    {
        if (! $item->queue->declaration->resolvable) {
            return new Refusal(RefusalCode::QueueItemLeavesByFact, 'This item leaves the list when what it is about is dealt with. It cannot be resolved here.', 'Only an item of a queue whose items have no fact that changes is resolved; this queue\'s items leave when their fact changes.');
        }

        return $this->connections->connection()->transaction(function () use ($item, $by): true {
            $this->lock($item);
            new QueueItemResolution([
                'queue_key' => $item->queue->declaration->key,
                'record_type' => $item->fact->type,
                'record_reference' => $item->fact->reference(),
                ...$this->keyColumns->columns($by, 'queue_item_resolutions', 'resolved'),
                'resolved_at' => CarbonImmutable::instance($this->clock->now()),
            ])->save();

            return true;
        });
    }

    /**
     * Add a person's note to an item. Inside a transaction, joined to the caller's, with somebody known
     * to be acting.
     *
     * @param  QueueItemInPath  $item  The item, in its queue now.
     * @param  Person  $person  Who wrote it.
     * @param  string  $text  What they wrote.
     * @return QueueItemState The item, with the note.
     */
    public function addNote(QueueItemInPath $item, Person $person, string $text): QueueItemState
    {
        return $this->connections->connection()->transaction(function () use ($item, $person, $text): QueueItemState {
            new QueueItemNote([
                'queue_key' => $item->queue->declaration->key,
                'record_type' => $item->fact->type,
                'record_reference' => $item->fact->reference(),
                'person_id' => $person->id,
                'text' => $text,
            ])->save();

            return $this->state($item);
        });
    }

    /**
     * The items with their assignments and notes, in the order given.
     *
     * @param  QueueInPath  $queue  Their queue.
     * @param  list<QueueFact>  $facts  The items.
     * @return list<QueueItemState>
     */
    private function states(QueueInPath $queue, array $facts): array
    {
        if ($facts === []) {
            return [];
        }
        $references = self::references($facts);
        $assignments = $this->countingAssignments($queue, $facts, $this->assignmentsOf($queue, $references));
        $notes = [];
        foreach (QueueItemNote::query()->where('queue_key', $queue->declaration->key->value)->whereIn('record_reference', $references)->orderBy('id')->get() as $note) {
            $notes[$note->record_type->value.':'.$note->record_reference][] = $note;
        }
        $personKeys = [
            ...array_map(static fn (QueueItemAssignment $assignment): int => $assignment->person_id, array_values($assignments)),
            ...array_map(static fn (QueueItemNote $note): int => $note->person_id, array_merge([], ...array_values($notes))),
        ];
        $people = Person::query()->whereKey(array_values(array_unique($personKeys)))->get()->keyBy('id');

        $states = [];
        foreach ($facts as $fact) {
            $itemKey = self::itemKey($fact);
            $assignment = $assignments[$itemKey] ?? null;
            $assignee = $assignment === null ? null : $people->get($assignment->person_id);
            $views = [];
            foreach ($notes[$itemKey] ?? [] as $note) {
                $author = $people->get($note->person_id);
                if ($author instanceof Person) {
                    $views[] = new QueueItemNoteView($note->publicId(), $author, $note->created_at->toDateTimeImmutable(), $note->text);
                }
            }
            $states[] = new QueueItemState(
                $fact,
                $assignee instanceof Person ? $assignee : null,
                $assignee instanceof Person ? $assignment->assigned_at->toDateTimeImmutable() : null,
                $views,
            );
        }

        return $states;
    }

    /**
     * The assignment rows of a queue for some items.
     *
     * @param  QueueInPath  $queue  The queue.
     * @param  list<string>  $references  The items' references.
     * @return list<QueueItemAssignment>
     */
    private function assignmentsOf(QueueInPath $queue, array $references): array
    {
        if ($references === []) {
            return [];
        }

        return array_values(QueueItemAssignment::query()->where('queue_key', $queue->declaration->key->value)->whereIn('record_reference', $references)->get()->all());
    }

    /**
     * The references of some items, each once.
     *
     * @param  list<QueueFact>  $facts  The items.
     * @return list<string>
     */
    private static function references(array $facts): array
    {
        return array_values(array_unique(array_map(static fn (QueueFact $fact): string => $fact->reference(), $facts)));
    }

    /**
     * Of some assignment rows, those that count for the items given, by the item's key.
     *
     * @param  QueueInPath  $queue  The queue.
     * @param  list<QueueFact>  $facts  The items.
     * @param  list<QueueItemAssignment>  $assignments  The assignment rows.
     * @return array<string, QueueItemAssignment>
     */
    private function countingAssignments(QueueInPath $queue, array $facts, array $assignments): array
    {
        $since = [];
        foreach ($facts as $fact) {
            $since[self::itemKey($fact)] = CarbonImmutable::instance($fact->since);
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
        $working = $this->working($queue, array_values(array_unique(array_map(static fn (QueueItemAssignment $assignment): int => $assignment->person_id, $timely))));

        return array_filter($timely, static fn (QueueItemAssignment $assignment): bool => in_array($assignment->person_id, $working, true));
    }

    /**
     * Of some people, by their row keys, those who can work a queue now: they hold one of its roles whole
     * and are not suspended.
     *
     * @param  QueueInPath  $queue  The queue.
     * @param  list<int>  $people  The people's row keys.
     * @return list<int>
     */
    private function working(QueueInPath $queue, array $people): array
    {
        if ($people === [] || $queue->roleKeys === []) {
            return [];
        }
        $holding = array_values(array_unique(array_map('intval', $this->roles->wholeHoldings()->whereIn('person_id', $people)->whereIn('role_id', $queue->roleKeys)->pluck('person_id')->all())));
        $suspended = $this->suspensions->suspendedAt($holding, CarbonImmutable::instance($this->clock->now())->toDateTimeImmutable());

        return array_values(array_diff($holding, $suspended));
    }

    /**
     * The assignment row of an item, counting or not.
     *
     * @param  QueueItemInPath  $item  The item.
     */
    private function assignmentOf(QueueItemInPath $item): ?QueueItemAssignment
    {
        return QueueItemAssignment::query()
            ->where('queue_key', $item->queue->declaration->key->value)
            ->where('record_type', $item->fact->type->value)
            ->where('record_reference', $item->fact->reference())
            ->first();
    }

    /**
     * Whether an assignment counts for an item as it holds now.
     *
     * @param  QueueItemInPath  $item  The item.
     * @param  QueueItemAssignment  $assignment  The assignment.
     */
    private function counts(QueueItemInPath $item, QueueItemAssignment $assignment): bool
    {
        return $this->countingAssignments($item->queue, [$item->fact], [$assignment]) !== [];
    }

    /**
     * An item's key among its queue's assignments and notes: the type of its record and its reference.
     *
     * @param  QueueFact  $fact  The item.
     */
    private static function itemKey(QueueFact $fact): string
    {
        return $fact->type->value.':'.$fact->reference();
    }

    /**
     * An item's key in a cursor: the type of its record and its id within the queue.
     *
     * @param  QueueFact  $fact  The item.
     */
    private static function cursorKey(QueueFact $fact): string
    {
        return $fact->type->value.':'.$fact->itemId()->value;
    }

    /**
     * Take the item's lock until the transaction ends, as an assignment, an unassignment, a resolution and
     * the check of each one's `If-Match` take it.
     *
     * @param  QueueItemInPath  $item  The item.
     *
     * @throws \RuntimeException When another holder keeps it past the wait.
     */
    public function lock(QueueItemInPath $item): void
    {
        $name = 'queues.item:'.$item->queue->declaration->key->value.':'.$item->fact->type->value.':'.$item->fact->reference();
        if (! $this->locks->takeForTransaction($name, self::LOCK_WAIT_SECONDS)) {
            throw new \RuntimeException('Another write of the queue item held its lock past the wait.');
        }
    }

    /**
     * An item's place in the order of the list: when its fact began, in UTC to the microsecond, then its
     * id.
     *
     * @param  QueueFact  $fact  The item.
     * @return array{0: string, 1: string}
     */
    private static function position(QueueFact $fact): array
    {
        return [CarbonImmutable::instance($fact->since)->utc()->format('Y-m-d\TH:i:s.u'), $fact->itemId()->value];
    }

    /**
     * The refusal of a person who does not work a queue, the same for an id of nobody (SEC-10).
     */
    public static function personDoesNotWorkQueue(): Refusal
    {
        return new Refusal(RefusalCode::PersonDoesNotWorkQueue, 'That person does not work this list. Choose someone who holds one of its roles.', 'personId names nobody who holds one of the roles the queue is given to and is not suspended.', ['personId' => 'Choose someone who works this list.']);
    }
}
