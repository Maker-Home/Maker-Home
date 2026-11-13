<?php

declare(strict_types=1);

namespace App\Services\Queues;

use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Models\Queues\QueueItemNote;
use App\Models\Queues\QueueItemTake;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\Queues\QueueFact;
use App\Support\Queues\QueueInPath;
use App\Support\Queues\QueueItemInPath;
use App\Support\Queues\QueueItemNoteView;
use App\Support\Queues\QueueItemState;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Pagination\Cursor;
use Psr\Clock\ClockInterface;

/**
 * The items of a queue with what people left on them (docs/design.md QUE-2, P6): the one place a queue's
 * items are listed and found, and taken, given back and noted.
 *
 * An item is what the queue's reader says now and is never stored; nobody ticks one off. The queue's
 * own records are the notes and the takes, each kept by the queue, the kind of record the item's fact is
 * about and that record's id. A take counts only while its item is in the queue and was taken since
 * the item's fact began, so it falls away by itself when the item leaves, and is not brought back by
 * the same record coming back later. Two people taking one item at once meet at a lock named for the
 * item, inside the operation's transaction: the first takes it and the second is refused.
 *
 * The items are in the order their facts began, the oldest first, and paged by a sealed cursor that
 * holds the last item's place in that order.
 */
final readonly class QueueItems
{
    /** How long a take waits for another take of the same item, in seconds. */
    private const float TAKE_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionInterface  $database  The transaction a change runs in.
     * @param  NamedLock  $locks  Keeps two takes of one item apart.
     * @param  CursorPager  $pager  Seals and opens cursors.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private ConnectionInterface $database,
        private NamedLock $locks,
        private CursorPager $pager,
        private ClockInterface $clock,
    ) {}

    /**
     * How many items the queue has now.
     *
     * @param  QueueInPath  $queue  The queue.
     */
    public function count(QueueInPath $queue): int
    {
        return count($queue->declaration->reader()->items());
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
        if (preg_match('/^[0-9A-Za-z]{22}$/', $id) !== 1) {
            return null;
        }
        foreach ($queue->declaration->reader()->items() as $fact) {
            if ($fact->recordId->value === $id) {
                return new QueueItemInPath($queue, $fact);
            }
        }

        return null;
    }

    /**
     * One page of the queue's items, the oldest first.
     *
     * @param  QueueInPath  $queue  The queue.
     * @param  ?bool  $taken  Only items that are, or are not, taken; null for both.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<QueueItemState>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(QueueInPath $queue, ?bool $taken, PageRequest $page): Page|Refusal
    {
        $after = null;
        if ($page->cursor !== null) {
            $after = $this->positionIn($page->cursor);
            if ($after === null) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
        }
        $states = $this->states($queue, $this->facts($queue));
        if ($taken !== null) {
            $states = array_values(array_filter($states, static fn (QueueItemState $state): bool => ($state->takenBy !== null) === $taken));
        }
        if ($after !== null) {
            $states = array_values(array_filter($states, static fn (QueueItemState $state): bool => self::position($state->fact) > $after));
        }
        $items = array_slice($states, 0, $page->limit);
        $next = null;
        if (count($states) > $page->limit) {
            $last = $items[count($items) - 1]->fact;
            [$since, $id] = self::position($last);
            $next = $this->pager->seal(new Cursor(['since' => $since, 'id' => $id]));
        }

        return new Page($items, $next);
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
     * Take an item for a person, so that nobody else works it. Taking one's own item again changes
     * nothing. Inside a transaction, joined to the caller's, with somebody known to be acting.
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
        return $this->database->transaction(function () use ($item, $person): QueueItemState|Refusal {
            $this->lock($item);
            $take = $this->takeOf($item);
            if ($take !== null && $this->counts($take, $item->fact)) {
                if ($take->person_id !== $person->id) {
                    return self::takenByAnother();
                }

                return $this->state($item);
            }
            $take ??= new QueueItemTake([
                'queue_key' => $item->queue->declaration->key,
                'record_kind' => $item->fact->kind,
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
        return $this->database->transaction(function () use ($item, $person): true|Refusal {
            $this->lock($item);
            $take = $this->takeOf($item);
            if ($take === null || ! $this->counts($take, $item->fact)) {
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
        return $this->database->transaction(function () use ($item, $person, $text): QueueItemState {
            new QueueItemNote([
                'queue_key' => $item->queue->declaration->key,
                'record_kind' => $item->fact->kind,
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
        $references = array_map(static fn (QueueFact $fact): string => $fact->recordId->value, $facts);
        $key = $queue->declaration->key->value;
        $takes = [];
        foreach (QueueItemTake::query()->where('queue_key', $key)->whereIn('record_reference', $references)->get() as $take) {
            $takes[$take->record_kind->value.':'.$take->record_reference] = $take;
        }
        $notes = [];
        foreach (QueueItemNote::query()->where('queue_key', $key)->whereIn('record_reference', $references)->orderBy('id')->get() as $note) {
            $notes[$note->record_kind->value.':'.$note->record_reference][] = $note;
        }
        $personKeys = [
            ...array_map(static fn (QueueItemTake $take): int => $take->person_id, array_values($takes)),
            ...array_map(static fn (QueueItemNote $note): int => $note->person_id, array_merge([], ...array_values($notes))),
        ];
        $people = Person::query()->whereKey(array_values(array_unique($personKeys)))->get()->keyBy('id');

        $states = [];
        foreach ($facts as $fact) {
            $itemKey = $fact->kind->value.':'.$fact->recordId->value;
            $take = $takes[$itemKey] ?? null;
            $taker = null;
            $takenAt = null;
            if ($take !== null && $this->counts($take, $fact)) {
                $found = $people->get($take->person_id);
                if ($found instanceof Person) {
                    $taker = $found;
                    $takenAt = $take->taken_at->toDateTimeImmutable();
                }
            }
            $views = [];
            foreach ($notes[$itemKey] ?? [] as $note) {
                $author = $people->get($note->person_id);
                if ($author instanceof Person) {
                    $views[] = new QueueItemNoteView($note->publicId(), $author, $note->created_at->toDateTimeImmutable(), $note->text);
                }
            }
            $states[] = new QueueItemState(
                $fact,
                $taker,
                $takenAt,
                $views,
            );
        }

        return $states;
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
            ->where('record_kind', $item->fact->kind->value)
            ->where('record_reference', $item->fact->recordId->value)
            ->first();
    }

    /**
     * Whether a take counts for an item as it holds now: it was taken since the item's fact began.
     *
     * @param  QueueItemTake  $take  The take.
     * @param  QueueFact  $fact  The item.
     */
    private function counts(QueueItemTake $take, QueueFact $fact): bool
    {
        return $take->taken_at->greaterThanOrEqualTo(CarbonImmutable::instance($fact->since));
    }

    /**
     * Take the item's lock until the transaction ends.
     *
     * @param  QueueItemInPath  $item  The item.
     *
     * @throws \RuntimeException When another holder keeps it past the wait.
     */
    private function lock(QueueItemInPath $item): void
    {
        $name = 'queues.item:'.$item->queue->declaration->key->value.':'.$item->fact->kind->value.':'.$item->fact->recordId->value;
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
