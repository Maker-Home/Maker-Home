<?php

declare(strict_types=1);

namespace App\Services\Tasks;

use App\Enums\Catalogue\TaskListKey;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Notifications\SharedPlace;
use App\Support\Tasks\TaskDetails;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;

/**
 * The tasks of a task list a place was told of without a post of their own (docs/design.md QUE-4, D154): the
 * working table `tasks_counted`, and the one way it is read and written.
 *
 * A task is known by its origin, the one its own post has: the task list, the type and id of its record and
 * the moment its fact began, so a task that leaves and comes back is a new task. A row says that task
 * needs no post of its own at one place, because a line that said how many more new tasks came counted
 * it, named by that line's origin, or because it was already waiting when the place began to be posted
 * each task, with no line. Nothing is ever inferred from a time. Reads and writes go in chunks, so a
 * task list of any size is read and written within what one statement may carry.
 */
final readonly class CountedTasks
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
     * The origin a task's own post has, which is also how this table knows the task: by its reference, the
     * record's id or, on a task list that counts repeats, the fingerprint its occurrences share, and never by a
     * grouped task's id, which a replacement of the master key changes, so no task is posted again for it.
     *
     * @param  TaskListKey  $taskList  The task list.
     * @param  TaskDetails  $detail  The task.
     */
    public static function itemOrigin(TaskListKey $taskList, TaskDetails $detail): string
    {
        return 'task.'.$taskList->value.'.'.$detail->type->value.'.'.$detail->reference().'.'.$detail->since->getTimestamp();
    }

    /**
     * Every task of a task list counted at a place, with the line that counted it.
     *
     * @param  TaskListKey  $taskList  The task list.
     * @param  SharedPlace  $place  The place.
     * @return array<string, ?string> The line's origin by the task's; null for a task waiting when the place began to be posted each task.
     */
    public function at(TaskListKey $taskList, SharedPlace $place): array
    {
        $counted = [];
        foreach ($this->rowsAt($taskList, $place)->orderBy('id')->get(['item_origin', 'line_origin']) as $row) {
            $counted[(string) $row->item_origin] = $row->line_origin === null ? null : (string) $row->line_origin;
        }

        return $counted;
    }

    /**
     * Record that tasks need no post of their own at a place. A task already recorded there keeps its row.
     *
     * @param  TaskListKey  $taskList  The task list.
     * @param  SharedPlace  $place  The place.
     * @param  list<string>  $itemOrigins  The tasks, by origin.
     * @param  ?string  $lineOrigin  The line that counted them; null for tasks waiting when the place began to be posted each task.
     */
    public function record(TaskListKey $taskList, SharedPlace $place, array $itemOrigins, ?string $lineOrigin): void
    {
        $now = CarbonImmutable::instance($this->clock->now())->format('Y-m-d H:i:s.uP');
        foreach (array_chunk(array_values(array_unique($itemOrigins)), self::CHUNK) as $chunk) {
            $rows = array_map(static fn (string $origin): array => [
                'task_list_key' => $taskList->value,
                'transport_id' => $place->pluginId->value,
                'place' => $place->place,
                'item_origin' => $origin,
                'line_origin' => $lineOrigin,
                'created_at' => $now,
            ], $chunk);
            $this->store->write(WorkingTable::TasksCounted, static fn (Builder $table): int => $table->insertOrIgnore($rows));
        }
    }

    /**
     * Forget tasks of a task list at a place, once they have left the task list.
     *
     * @param  TaskListKey  $taskList  The task list.
     * @param  SharedPlace  $place  The place.
     * @param  list<string>  $itemOrigins  The tasks, by origin.
     */
    public function forget(TaskListKey $taskList, SharedPlace $place, array $itemOrigins): void
    {
        foreach (array_chunk(array_values(array_unique($itemOrigins)), self::CHUNK) as $chunk) {
            $this->store->write(WorkingTable::TasksCounted, fn (Builder $table): int => $this->scoped($table, $taskList, $place)->whereIn('item_origin', $chunk)->delete());
        }
    }

    /**
     * A read of a task list's rows at a place.
     *
     * @param  TaskListKey  $taskList  The task list.
     * @param  SharedPlace  $place  The place.
     */
    private function rowsAt(TaskListKey $taskList, SharedPlace $place): Builder
    {
        return $this->scoped($this->store->table(WorkingTable::TasksCounted), $taskList, $place);
    }

    /**
     * Narrow a builder of the table to a task list's rows at a place.
     *
     * @param  Builder  $table  The builder.
     * @param  TaskListKey  $taskList  The task list.
     * @param  SharedPlace  $place  The place.
     */
    private function scoped(Builder $table, TaskListKey $taskList, SharedPlace $place): Builder
    {
        return $table->where('task_list_key', $taskList->value)->where('transport_id', $place->pluginId->value)->where('place', $place->place);
    }
}
