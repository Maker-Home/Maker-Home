<?php

declare(strict_types=1);

namespace App\Services\Queues;

use App\Contracts\NamedLock;
use App\Contracts\People\Suspensions;
use App\Contracts\Queues\PagedQueueReader;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Models\Queues\QueueItemNote;
use App\Models\Queues\QueueItemTake;
use App\Services\Permissions\RoleHoldings;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\Queues\QueueFact;
use App\Support\Queues\QueueInPath;
use App\Support\Queues\QueueItemInPath;
use App\Support\Queues\QueueItemNoteView;
use App\Support\Queues\QueueItemsSummary;
use App\Support\Queues\QueueItemState;
use App\Support\Queues\QueueSettingNames;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Pagination\Cursor;
use Psr\Clock\ClockInterface;

/**
 * The items of a queue with what people left on them (docs/design.md QUE-2, P6): the one place a queue's
 * items are listed, counted and found, and taken, given back and noted.
 *
 * An item is what the queue's reader says now and is never stored; nobody ticks one off. The queue's
 * own records are the notes and the takes, each kept by the queue, the type of record the item's fact is
 * about and that record's id. A take counts only while all of these hold, read when the item is read:
 * its item is in the queue and was taken since the item's fact began; it was taken within the time the
 * setting gives (R105), which the taker renews by taking the item again; and its taker still holds one
 * of the queue's roles and is not suspended. So it falls away by itself when the item leaves, when it is
 * forgotten, and when its taker can no longer work the queue, and an item whose take does not count is
 * untaken for everyone. Nothing removes the row. Two people taking one item at once meet at a lock
 * named for the item, inside the operation's transaction: the first takes it and the second is refused.
 *
 * A caller is given only the items {@see NamesShown::itemsGiven()} says they may see (R106): the others
 * are in neither their list nor their count. The items are in the order their facts began, the oldest
 * first, and paged by a sealed cursor that holds the last item's place in that order. A reader that reads
 * a page in the database ({@see PagedQueueReader}) is asked for that page alone where nothing else
 * filters the list; any other list is the reader's whole answer, filtered here. Takes and notes are
 * read for the items found: those of the page shown, and those of every item only where the list is
 * filtered by being taken.
 */
final readonly class QueueItems
{
    /** How long a take waits for another take of the same item, in seconds. */
    private const float TAKE_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a change runs in. Its default connection is asked at each call.
     * @param  NamedLock  $locks  Keeps two takes of one item apart.
     * @param  CursorPager  $pager  Seals and opens cursors.
     * @param  ClockInterface  $clock  The time now.
     * @param  SettingsReader  $settings  How long a take holds.
     * @param  RoleHoldings  $roles  Whether a taker still holds one of the queue's roles.
     * @param  Suspensions  $suspensions  Whether a taker is suspended.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private CursorPager $pager,
        private ClockInterface $clock,
        private SettingsReader $settings,
        private RoleHoldings $roles,
        private Suspensions $suspensions,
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
            $first = $count === 0 ? [] : $reader->after(null, 1);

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
     * An item of the queue by its id, while it is in the queue: the reader reads that one record.
     *
     * @param  QueueInPath  $queue  The queue.
     * @param  string  $id  The id as a path gave it.
     */
    public function find(QueueInPath $queue, string $id): ?QueueItemInPath
    {
        $recordId = PublicId::fromText($id);
        if (! $recordId instanceof PublicId) {
            return null;
        }
        $fact = $queue->declaration->reader()->find($recordId);

        return $fact === null ? null : new QueueItemInPath($queue, $fact);
    }

    /**
     * One page of the queue's items a caller is given, the oldest first.
     *
     * @param  QueueInPath  $queue  The queue.
     * @param  ?bool  $taken  Only items that are, or are not, taken; null for both.
     * @param  PageRequest  $page  The page asked for.
     * @param  ?\Closure(list<QueueFact>): list<QueueFact>  $given  Of some items, those the caller is given; null for every item.
     * @return Page<QueueItemState>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(QueueInPath $queue, ?bool $taken, PageRequest $page, ?\Closure $given = null): Page|Refusal
    {
        $after = null;
        if ($page->cursor !== null) {
            $after = $this->positionIn($page->cursor);
            if ($after === null) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
        }
        $reader = $queue->declaration->reader();
        if ($reader instanceof PagedQueueReader && $given === null && $taken === null) {
            $facts = $reader->after($after, $page->limit + 1);
            // The reader pages itself, so the whole is its count of the queue.
            $whole = $page->returnTotalSize ? $reader->count() : null;
        } else {
            // The whole queue as this caller is given it under the filter, in order, then the cursor, then the page.
            $facts = $this->facts($queue);
            if ($given !== null) {
                $facts = $given($facts);
            }
            if ($taken !== null) {
                $counting = $this->countingTakes($queue, $facts, $this->takesOf($queue, self::references($facts)));
                $facts = array_values(array_filter($facts, static fn (QueueFact $fact): bool => isset($counting[self::itemKey($fact)]) === $taken));
            }
            $whole = count($facts);
            if ($after !== null) {
                $facts = array_values(array_filter($facts, static fn (QueueFact $fact): bool => self::position($fact) > $after));
            }
        }
        $shown = array_slice($facts, 0, $page->limit);
        $next = null;
        if (count($facts) > $page->limit) {
            [$since, $id] = self::position($shown[count($shown) - 1]);
            $next = $this->pager->seal(new Cursor(['since' => $since, 'id' => $id]));
        }

        return Page::counted($this->states($queue, $shown), $next, $page, $whole);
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
     * Take an item for a person, so that nobody else works it. Taking one's own item again renews the
     * take from now. Inside a transaction, joined to the caller's, with somebody known to be acting.
     *
     * @param  QueueItemInPath  $item  The item, in its queue now.
     * @param  Person  $person  Who takes it.
     * @return QueueItemState|Refusal The item, taken; a refusal with code `takenByAnother` when another
     *                                person holds it.
     *
     * @throws \RuntimeException When another take of the item holds its lock past the wait.
     */
    public function take(QueueItemInPath $item, Person $person): QueueItemState|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($item, $person): QueueItemState|Refusal {
            $this->lock($item);
            $take = $this->takeOf($item);
            if ($take !== null && $this->counts($item, $take) && $take->person_id !== $person->id) {
                return self::takenByAnother();
            }
            $take ??= new QueueItemTake([
                'queue_key' => $item->queue->declaration->key,
                'record_type' => $item->fact->type,
                'record_reference' => $item->fact->recordId->value,
            ]);
            $take->fill(['person_id' => $person->id, 'taken_at' => CarbonImmutable::instance($this->clock->now())]);
            $take->save();

            return $this->state($item);
        });
    }

    /**
     * Give back an item a person took. An item nobody holds is given back with nothing changed. Inside
     * a transaction, joined to the caller's, with somebody known to be acting.
     *
     * @param  QueueItemInPath  $item  The item, in its queue now.
     * @param  Person  $person  Who gives it back.
     * @return true|Refusal A refusal with code `takenByAnother` when another person holds it.
     *
     * @throws \RuntimeException When a take of the item holds its lock past the wait.
     */
    public function release(QueueItemInPath $item, Person $person): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($item, $person): true|Refusal {
            $this->lock($item);
            $take = $this->takeOf($item);
            if ($take === null || ! $this->counts($item, $take)) {
                return true;
            }
            if ($take->person_id !== $person->id) {
                return self::takenByAnother();
            }
            $take->delete();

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
                'record_reference' => $item->fact->recordId->value,
                'person_id' => $person->id,
                'text' => $text,
            ])->save();

            return $this->state($item);
        });
    }

    /**
     * The items with their takes and notes, in the order given.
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
        $takes = $this->countingTakes($queue, $facts, $this->takesOf($queue, $references));
        $notes = [];
        foreach (QueueItemNote::query()->where('queue_key', $queue->declaration->key->value)->whereIn('record_reference', $references)->orderBy('id')->get() as $note) {
            $notes[$note->record_type->value.':'.$note->record_reference][] = $note;
        }
        $personKeys = [
            ...array_map(static fn (QueueItemTake $take): int => $take->person_id, array_values($takes)),
            ...array_map(static fn (QueueItemNote $note): int => $note->person_id, array_merge([], ...array_values($notes))),
        ];
        $people = Person::query()->whereKey(array_values(array_unique($personKeys)))->get()->keyBy('id');

        $states = [];
        foreach ($facts as $fact) {
            $itemKey = self::itemKey($fact);
            $take = $takes[$itemKey] ?? null;
            $taker = $take === null ? null : $people->get($take->person_id);
            $views = [];
            foreach ($notes[$itemKey] ?? [] as $note) {
                $author = $people->get($note->person_id);
                if ($author instanceof Person) {
                    $views[] = new QueueItemNoteView($note->publicId(), $author, $note->created_at->toDateTimeImmutable(), $note->text);
                }
            }
            $states[] = new QueueItemState(
                $fact,
                $taker instanceof Person ? $taker : null,
                $taker instanceof Person ? $take->taken_at->toDateTimeImmutable() : null,
                $views,
            );
        }

        return $states;
    }

    /**
     * The take rows of a queue for some records.
     *
     * @param  QueueInPath  $queue  The queue.
     * @param  list<string>  $references  The records' ids.
     * @return list<QueueItemTake>
     */
    private function takesOf(QueueInPath $queue, array $references): array
    {
        if ($references === []) {
            return [];
        }

        return array_values(QueueItemTake::query()->where('queue_key', $queue->declaration->key->value)->whereIn('record_reference', $references)->get()->all());
    }

    /**
     * The ids of the records some items are about, each once.
     *
     * @param  list<QueueFact>  $facts  The items.
     * @return list<string>
     */
    private static function references(array $facts): array
    {
        return array_values(array_unique(array_map(static fn (QueueFact $fact): string => $fact->recordId->value, $facts)));
    }

    /**
     * Of some take rows, those that count for the items given, by the item's key.
     *
     * @param  QueueInPath  $queue  The queue.
     * @param  list<QueueFact>  $facts  The items.
     * @param  list<QueueItemTake>  $takes  The take rows.
     * @return array<string, QueueItemTake>
     */
    private function countingTakes(QueueInPath $queue, array $facts, array $takes): array
    {
        $since = [];
        foreach ($facts as $fact) {
            $since[self::itemKey($fact)] = CarbonImmutable::instance($fact->since);
        }
        $now = CarbonImmutable::instance($this->clock->now());
        $oldest = $now->subSeconds(max(1, $this->settings->integer(QueueSettingNames::TAKE_SECONDS)));
        $timely = [];
        foreach ($takes as $take) {
            $itemKey = $take->record_type->value.':'.$take->record_reference;
            $began = $since[$itemKey] ?? null;
            if ($began !== null && $take->taken_at->greaterThanOrEqualTo($began) && $take->taken_at->greaterThan($oldest)) {
                $timely[$itemKey] = $take;
            }
        }
        if ($timely === [] || $queue->roleKeys === []) {
            return [];
        }
        $takers = array_values(array_unique(array_map(static fn (QueueItemTake $take): int => $take->person_id, $timely)));
        $working = array_map('intval', $this->roles->wholeHoldings()->whereIn('person_id', $takers)->whereIn('role_id', $queue->roleKeys)->pluck('person_id')->all());
        $suspended = $this->suspensions->suspendedAt($takers, $now->toDateTimeImmutable());

        return array_filter($timely, static fn (QueueItemTake $take): bool => in_array($take->person_id, $working, true) && ! in_array($take->person_id, $suspended, true));
    }

    /**
     * The take row of an item, counting or not.
     *
     * @param  QueueItemInPath  $item  The item.
     */
    private function takeOf(QueueItemInPath $item): ?QueueItemTake
    {
        return QueueItemTake::query()
            ->where('queue_key', $item->queue->declaration->key->value)
            ->where('record_type', $item->fact->type->value)
            ->where('record_reference', $item->fact->recordId->value)
            ->first();
    }

    /**
     * Whether a take counts for an item as it holds now.
     *
     * @param  QueueItemInPath  $item  The item.
     * @param  QueueItemTake  $take  The take.
     */
    private function counts(QueueItemInPath $item, QueueItemTake $take): bool
    {
        return $this->countingTakes($item->queue, [$item->fact], [$take]) !== [];
    }

    /**
     * An item's key among its queue's takes and notes: the type of its record and the record's id.
     *
     * @param  QueueFact  $fact  The item.
     */
    private static function itemKey(QueueFact $fact): string
    {
        return $fact->type->value.':'.$fact->recordId->value;
    }

    /**
     * Take the item's lock until the transaction ends, as a take, a give back and the check of either's
     * `If-Match` take it.
     *
     * @param  QueueItemInPath  $item  The item.
     *
     * @throws \RuntimeException When another holder keeps it past the wait.
     */
    public function lock(QueueItemInPath $item): void
    {
        $name = 'queues.item:'.$item->queue->declaration->key->value.':'.$item->fact->type->value.':'.$item->fact->recordId->value;
        if (! $this->locks->takeForTransaction($name, self::TAKE_WAIT_SECONDS)) {
            throw new \RuntimeException('Another take of the queue item held its lock past the wait.');
        }
    }

    /**
     * Where a cursor says the page before ended, or null when it is not one this list sealed.
     *
     * @param  string  $sealed  The cursor as sent.
     * @return ?array{0: string, 1: string}
     */
    private function positionIn(string $sealed): ?array
    {
        $cursor = $this->pager->open($sealed);
        $since = $cursor?->toArray()['since'] ?? null;
        $id = $cursor?->toArray()['id'] ?? null;

        return is_string($since) && is_string($id) && PublicId::fromText($id) instanceof PublicId ? [$since, $id] : null;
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
        return [CarbonImmutable::instance($fact->since)->utc()->format('Y-m-d\TH:i:s.u'), $fact->recordId->value];
    }

    /**
     * The refusal of an item another person holds.
     */
    private static function takenByAnother(): Refusal
    {
        return new Refusal(RefusalCode::TakenByAnother, 'Someone else has taken this item.', 'Another person holds this item; it can be taken once they give it back or it leaves the queue.');
    }
}
