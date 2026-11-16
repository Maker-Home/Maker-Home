<?php

declare(strict_types=1);

namespace Tests\Support\Queues;

use App\Contracts\Queues\PagedQueueReader;
use App\Support\PublicId;
use App\Support\Queues\QueueFact;
use Carbon\CarbonImmutable;

/**
 * A queue reader for tests that reads a page as a reader in the database does: it answers the facts it
 * was given, and counts how often it was read whole, counted and read a page at a time.
 */
final class PagedListedFacts implements PagedQueueReader
{
    /** How many times its items were asked for whole. */
    public int $asked = 0;

    /** How many times it was counted. */
    public int $counted = 0;

    /** How many pages were asked for. */
    public int $paged = 0;

    /**
     * @param  list<QueueFact>  $facts  The items it answers.
     */
    public function __construct(public array $facts) {}

    /**
     * The items it was given.
     *
     * @return list<QueueFact>
     */
    #[\Override]
    public function items(): array
    {
        $this->asked++;

        return $this->facts;
    }

    /**
     * How many items it was given.
     */
    #[\Override]
    public function count(): int
    {
        $this->counted++;

        return count($this->facts);
    }

    /**
     * The item it was given about one record.
     *
     * @param  PublicId  $recordId  The record's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?QueueFact
    {
        foreach ($this->facts as $fact) {
            if ($fact->recordId->value === $recordId->value) {
                return $fact;
            }
        }

        return null;
    }

    /**
     * The items after a place in the order, the oldest first.
     *
     * @param  ?array{0: string, 1: string}  $after  The place of the last item of the page before; null for the first page.
     * @param  int  $limit  The most items to read.
     * @return list<QueueFact>
     */
    #[\Override]
    public function after(?array $after, int $limit): array
    {
        $this->paged++;
        $facts = $this->facts;
        usort($facts, static fn (QueueFact $one, QueueFact $other): int => self::position($one) <=> self::position($other));
        if ($after !== null) {
            $facts = array_values(array_filter($facts, static fn (QueueFact $fact): bool => self::position($fact) > $after));
        }

        return array_slice($facts, 0, $limit);
    }

    /**
     * An item's place in the order: when its fact began, in UTC to the microsecond, then its id.
     *
     * @param  QueueFact  $fact  The item.
     * @return array{0: string, 1: string}
     */
    private static function position(QueueFact $fact): array
    {
        return [CarbonImmutable::instance($fact->since)->utc()->format('Y-m-d\TH:i:s.u'), $fact->recordId->value];
    }
}
