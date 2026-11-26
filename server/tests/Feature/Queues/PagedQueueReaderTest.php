<?php

declare(strict_types=1);

namespace Tests\Feature\Queues;

use App\Contracts\Queues\QueueReader;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Queues\QueueRecordType;
use App\Services\Queues\QueueItems;
use App\Support\PublicIdGenerator;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueFact;
use App\Support\Queues\QueueInPath;
use App\Support\Queues\QueuePosting;
use Tests\Support\Queues\PagedListedFacts;
use Tests\TestCase;

/**
 * A queue whose reader pages itself (docs/design.md QUE-2): its summary is its count and its first item,
 * read in the database, never the whole queue.
 */
final class PagedQueueReaderTest extends TestCase
{
    public function test_a_reader_that_reads_a_page_is_asked_its_count_and_its_first_item(): void
    {
        $ids = $this->app->make(PublicIdGenerator::class);
        $at = new \DateTimeImmutable('-3 days', new \DateTimeZone('UTC'));
        $newest = new QueueFact(QueueRecordType::IntegrationKey, $ids->next(), null, $at->modify('+2 days'));
        $oldest = new QueueFact(QueueRecordType::IntegrationKey, $ids->next(), null, $at);
        $reader = new PagedListedFacts([$newest, $oldest]);
        $queue = self::queue($reader);
        $items = $this->app->make(QueueItems::class);

        $summary = $items->summary($queue);
        $this->assertSame(2, $summary->count);
        $this->assertSame($oldest->since, $summary->oldestSince);
        $this->assertSame([0, 1, 1], [$reader->asked, $reader->counted, $reader->paged], 'It is not read whole: a count and a page of one, read in the database.');

        $reader->facts = [];
        $empty = $items->summary($queue);
        $this->assertSame(0, $empty->count);
        $this->assertNull($empty->oldestSince);
        $this->assertSame(1, $reader->paged, 'An empty queue is not asked for its query.');

        $reader->facts = [$newest, $oldest];
        $given = $items->summary($queue, static fn (array $facts): array => array_values(array_filter($facts, static fn (QueueFact $fact): bool => $fact !== $oldest)));
        $this->assertSame($newest->since, $given->oldestSince, 'Where only some items are given, the reader is read whole and those are kept.');
        $this->assertSame(1, $reader->asked);
    }

    /**
     * A queue given to two roles, read by a reader of the test's own.
     *
     * @param  QueueReader  $reader  Its reader.
     */
    private static function queue(QueueReader $reader): QueueInPath
    {
        return new QueueInPath(new QueueDeclaration(QueueKey::GuardianMissing, 'Sample queue', [], static fn (): QueueReader => $reader), null, [7, 9], [], QueuePosting::none());
    }
}
