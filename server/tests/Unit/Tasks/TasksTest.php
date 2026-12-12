<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Tasks\TaskRecordType;
use App\Services\Tasks\Tasks;
use App\Support\PublicIdGenerator;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListInPath;
use App\Support\Tasks\TaskListPosting;
use Tests\Support\Tasks\ListedDetails;
use Tests\TestCase;

/**
 * How a task list's tasks are found and ordered (docs/design.md QUE-2, P6): each time they are asked for,
 * from the task list's reader, the oldest fact first and an id breaking a tie; an item is found by its
 * record's id only while the reader gives it.
 */
final class TasksTest extends TestCase
{
    public function test_items_are_read_afresh_each_time_the_oldest_first(): void
    {
        $ids = $this->app->make(PublicIdGenerator::class);
        $at = new \DateTimeImmutable('-3 days', new \DateTimeZone('UTC'));
        $newest = new TaskDetails(TaskRecordType::Person, $ids->next(), null, $at->modify('+2 days'));
        $oldest = new TaskDetails(TaskRecordType::Person, $ids->next(), null, $at);
        $reader = new ListedDetails([$newest, $oldest]);
        $taskList = self::taskList($reader);
        $items = $this->app->make(Tasks::class);

        $this->assertSame([$oldest, $newest], $items->getDetails($taskList));
        $this->assertSame(2, $items->summary($taskList)->count);
        $reader->details = [$newest];
        $this->assertSame(1, $items->summary($taskList)->count, 'Nothing is kept between asks.');
        $this->assertSame(3, $reader->asked, 'A reader that cannot read a page is read whole, once for each summary.');
        $this->assertSame(0, $items->summary($taskList, static fn (array $details): array => array_values(array_filter($details, static fn (TaskDetails $detail): bool => $detail !== $newest)))->count, 'A caller\'s count is of the items they are given.');
    }

    public function test_a_summary_gives_when_the_oldest_item_the_caller_is_given_began(): void
    {
        $ids = $this->app->make(PublicIdGenerator::class);
        $at = new \DateTimeImmutable('-3 days', new \DateTimeZone('UTC'));
        $newest = new TaskDetails(TaskRecordType::Person, $ids->next(), null, $at->modify('+2 days'));
        $middle = new TaskDetails(TaskRecordType::Person, $ids->next(), null, $at->modify('+1 day'));
        $oldest = new TaskDetails(TaskRecordType::Person, $ids->next(), null, $at);
        $reader = new ListedDetails([$newest, $oldest, $middle]);
        $taskList = self::taskList($reader);
        $items = $this->app->make(Tasks::class);

        $whole = $items->summary($taskList);
        $this->assertSame(3, $whole->count);
        $this->assertSame($oldest->since, $whole->oldestSince, 'The oldest is the earliest fact, whatever order the reader gives.');
        $this->assertSame(1, $reader->asked, 'Count and oldest come from one reading.');

        $notOldest = $items->summary($taskList, static fn (array $details): array => array_values(array_filter($details, static fn (TaskDetails $detail): bool => $detail !== $oldest)));
        $this->assertSame(2, $notOldest->count);
        $this->assertSame($middle->since, $notOldest->oldestSince, 'An item the caller is not given moves neither the count nor the oldest.');

        $none = $items->summary($taskList, static fn (array $details): array => []);
        $this->assertSame(0, $none->count);
        $this->assertNull($none->oldestSince, 'With nothing given there is no oldest.');
    }

    public function test_an_item_is_found_by_its_record_s_id_only_while_it_is_in_the_task_list(): void
    {
        $ids = $this->app->make(PublicIdGenerator::class);
        $detail = new TaskDetails(TaskRecordType::IntegrationKey, $ids->next(), null, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $reader = new ListedDetails([$detail]);
        $taskList = self::taskList($reader);
        $items = $this->app->make(Tasks::class);

        $found = $items->find($taskList, $detail->recordId->value);
        $this->assertNotNull($found);
        $this->assertSame($detail, $found->detail);
        $this->assertSame($taskList->roleKeys, $found->roleKeys(), 'An item is reached through its task list\'s roles.');
        $this->assertNull($items->find($taskList, $ids->next()->value));
        $this->assertNull($items->find($taskList, 'not an id'));
        $reader->details = [];
        $this->assertNull($items->find($taskList, $detail->recordId->value), 'An item that left is not found.');
    }

    /**
     * A task list given to two roles, read by a reader of the test's own.
     *
     * @param  TaskListReader  $reader  Its reader.
     */
    private static function taskList(TaskListReader $reader): TaskListInPath
    {
        return new TaskListInPath(new TaskListDeclaration(TaskListKey::GuardianMissing, 'Sample list', [], static fn (): TaskListReader => $reader), null, [7, 9], [], TaskListPosting::none());
    }
}
