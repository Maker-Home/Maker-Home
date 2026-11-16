<?php

declare(strict_types=1);

namespace Tests\Unit\Queues;

use App\Contracts\Queues\QueueReader;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Queues\QueueRecordType;
use App\Services\Queues\QueueItems;
use App\Support\PublicIdGenerator;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueFact;
use App\Support\Queues\QueueInPath;
use App\Support\Queues\QueuePosting;
use Tests\Support\Queues\ListedFacts;
use Tests\TestCase;

/**
 * How a queue's items are found and ordered (docs/design.md QUE-2, P6): each time they are asked for,
 * from the queue's reader, the oldest fact first and an id breaking a tie; an item is found by its
 * record's id only while the reader gives it.
 */
final class QueueItemsTest extends TestCase
{
    public function test_items_are_read_afresh_each_time_the_oldest_first(): void
    {
        $ids = $this->app->make(PublicIdGenerator::class);
        $at = new \DateTimeImmutable('-3 days', new \DateTimeZone('UTC'));
        $newest = new QueueFact(QueueRecordType::Person, $ids->next(), null, $at->modify('+2 days'));
        $oldest = new QueueFact(QueueRecordType::Person, $ids->next(), null, $at);
        $reader = new ListedFacts([$newest, $oldest]);
        $queue = self::queue($reader);
        $items = $this->app->make(QueueItems::class);

        $this->assertSame([$oldest, $newest], $items->facts($queue));
        $this->assertSame(2, $items->count($queue));
        $reader->facts = [$newest];
        $this->assertSame(1, $items->count($queue), 'Nothing is kept between asks.');
        $this->assertSame(1, $reader->asked, 'A count asks the reader\'s count, not its items.');
        $this->assertSame(0, $items->count($queue, static fn (array $facts): array => array_values(array_filter($facts, static fn (QueueFact $fact): bool => $fact !== $newest))), 'A caller\'s count is of the items they are given.');
    }

    public function test_an_item_is_found_by_its_record_s_id_only_while_it_is_in_the_queue(): void
    {
        $ids = $this->app->make(PublicIdGenerator::class);
        $fact = new QueueFact(QueueRecordType::IntegrationKey, $ids->next(), null, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $reader = new ListedFacts([$fact]);
        $queue = self::queue($reader);
        $items = $this->app->make(QueueItems::class);

        $found = $items->find($queue, $fact->recordId->value);
        $this->assertNotNull($found);
        $this->assertSame($fact, $found->fact);
        $this->assertSame($queue->roleKeys, $found->roleKeys(), 'An item is reached through its queue\'s roles.');
        $this->assertNull($items->find($queue, $ids->next()->value));
        $this->assertNull($items->find($queue, 'not an id'));
        $reader->facts = [];
        $this->assertNull($items->find($queue, $fact->recordId->value), 'An item that left is not found.');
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
