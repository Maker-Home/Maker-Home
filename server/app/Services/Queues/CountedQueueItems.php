<?php

declare(strict_types=1);

namespace App\Services\Queues;

use App\Enums\Catalogue\QueueKey;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Notifications\SharedPlace;
use App\Support\Queues\QueueFact;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;

/**
 * The items of a queue a place was told of without a post of their own (docs/design.md QUE-4, D154): the
 * working table `queue_items_counted`, and the one way it is read and written.
 *
 * An item is known by its origin, the one its own post has: the queue, the type and id of its record and
 * the moment its fact began, so an item that leaves and comes back is a new item. A row says that item
 * needs no post of its own at one place, because a line that said how many more new items came counted
 * it, named by that line's origin, or because it was already waiting when the place began to be posted
 * each item, with no line. Nothing is ever inferred from a time. Reads and writes go in chunks, so a
 * queue of any size is read and written within what one statement may carry.
 */
final readonly class CountedQueueItems
{
    /** The most values one statement carries. */
    private const int CHUNK = 1000;

    /**
     * @param  WorkingStore  $store  Writes the table.
     * @param  ClockInterface  $clock  When a row is made.
     */
    public function __construct(
        private WorkingStore $store,
        private ClockInterface $clock,
    ) {}

    /**
     * The origin an item's own post has, which is also how this table knows the item: by its reference, the
     * record's id or, on a queue that counts repeats, the fingerprint its occurrences share, and never by a
     * grouped item's id, which a replacement of the master key changes, so no item is posted again for it.
     *
     * @param  QueueKey  $queue  The queue.
     * @param  QueueFact  $fact  The item.
     */
    public static function itemOrigin(QueueKey $queue, QueueFact $fact): string
    {
        return 'queueItem.'.$queue->value.'.'.$fact->type->value.'.'.$fact->reference().'.'.$fact->since->getTimestamp();
    }

    /**
     * Every item of a queue counted at a place, with the line that counted it.
     *
     * @param  QueueKey  $queue  The queue.
     * @param  SharedPlace  $place  The place.
     * @return array<string, ?string> The line's origin by the item's; null for an item waiting when the place began to be posted each item.
     */
    public function at(QueueKey $queue, SharedPlace $place): array
    {
        $counted = [];
        foreach ($this->rowsAt($queue, $place)->orderBy('id')->get(['item_origin', 'line_origin']) as $row) {
            $counted[(string) $row->item_origin] = $row->line_origin === null ? null : (string) $row->line_origin;
        }

        return $counted;
    }

    /**
     * Record that items need no post of their own at a place. An item already recorded there keeps its row.
     *
     * @param  QueueKey  $queue  The queue.
     * @param  SharedPlace  $place  The place.
     * @param  list<string>  $itemOrigins  The items, by origin.
     * @param  ?string  $lineOrigin  The line that counted them; null for items waiting when the place began to be posted each item.
     */
    public function record(QueueKey $queue, SharedPlace $place, array $itemOrigins, ?string $lineOrigin): void
    {
        $now = CarbonImmutable::instance($this->clock->now())->format('Y-m-d H:i:s.uP');
        foreach (array_chunk(array_values(array_unique($itemOrigins)), self::CHUNK) as $chunk) {
            $rows = array_map(static fn (string $origin): array => [
                'queue_key' => $queue->value,
                'transport_id' => $place->pluginId->value,
                'place' => $place->place,
                'item_origin' => $origin,
                'line_origin' => $lineOrigin,
                'created_at' => $now,
            ], $chunk);
            $this->store->write(WorkingTable::QueueItemsCounted, static fn (Builder $table): int => $table->insertOrIgnore($rows));
        }
    }

    /**
     * Forget items of a queue at a place, once they have left the queue.
     *
     * @param  QueueKey  $queue  The queue.
     * @param  SharedPlace  $place  The place.
     * @param  list<string>  $itemOrigins  The items, by origin.
     */
    public function forget(QueueKey $queue, SharedPlace $place, array $itemOrigins): void
    {
        foreach (array_chunk(array_values(array_unique($itemOrigins)), self::CHUNK) as $chunk) {
            $this->store->write(WorkingTable::QueueItemsCounted, fn (Builder $table): int => $this->scoped($table, $queue, $place)->whereIn('item_origin', $chunk)->delete());
        }
    }

    /**
     * A read of a queue's rows at a place.
     *
     * @param  QueueKey  $queue  The queue.
     * @param  SharedPlace  $place  The place.
     */
    private function rowsAt(QueueKey $queue, SharedPlace $place): Builder
    {
        return $this->scoped($this->store->table(WorkingTable::QueueItemsCounted), $queue, $place);
    }

    /**
     * Narrow a builder of the table to a queue's rows at a place.
     *
     * @param  Builder  $table  The builder.
     * @param  QueueKey  $queue  The queue.
     * @param  SharedPlace  $place  The place.
     */
    private function scoped(Builder $table, QueueKey $queue, SharedPlace $place): Builder
    {
        return $table->where('queue_key', $queue->value)->where('transport_id', $place->pluginId->value)->where('place', $place->place);
    }
}
