<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Tasks\TaskRecordType;
use App\Services\Tasks\Tasks;
use App\Support\PublicIdGenerator;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListInPath;
use App\Support\Tasks\TaskListPosting;
use Tests\Support\Tasks\PagedListedDetails;
use Tests\TestCase;

/**
 * A task list whose reader pages itself (docs/design.md QUE-2): its summary is its count and its first item,
 * read in the database, never the whole task list.
 */
final class PagedTaskListReaderTest extends TestCase
{
    public function test_a_reader_that_reads_a_page_is_asked_its_count_and_its_first_item(): void
    {
        $ids = $this->app->make(PublicIdGenerator::class);
        $at = new \DateTimeImmutable('-3 days', new \DateTimeZone('UTC'));
        $newest = new TaskDetails(TaskRecordType::IntegrationKey, $ids->next(), null, $at->modify('+2 days'));
        $oldest = new TaskDetails(TaskRecordType::IntegrationKey, $ids->next(), null, $at);
        $reader = new PagedListedDetails([$newest, $oldest]);
        $taskList = self::taskList($reader);
        $items = $this->app->make(Tasks::class);

        $summary = $items->summary($taskList);
        $this->assertSame(2, $summary->count);
        $this->assertSame($oldest->since, $summary->oldestSince);
        $this->assertSame([0, 1, 1], [$reader->asked, $reader->counted, $reader->paged], 'It is not read whole: a count and a page of one, read in the database.');

        $reader->details = [];
        $empty = $items->summary($taskList);
        $this->assertSame(0, $empty->count);
        $this->assertNull($empty->oldestSince);
        $this->assertSame(1, $reader->paged, 'An empty task list is not asked for its query.');

        $reader->details = [$newest, $oldest];
        $given = $items->summary($taskList, static fn (array $details): array => array_values(array_filter($details, static fn (TaskDetails $detail): bool => $detail !== $oldest)));
        $this->assertSame($newest->since, $given->oldestSince, 'Where only some items are given, the reader is read whole and those are kept.');
        $this->assertSame(1, $reader->asked);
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
