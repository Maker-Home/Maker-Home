<?php

declare(strict_types=1);

namespace App\Support\Queues;

use App\Enums\Queues\HeldType;

/**
 * How many things of one type a person still holds (docs/design.md MEM-19), as the part that keeps them
 * answers now, and since when the oldest of them has been held. Computed when asked and never stored.
 */
final readonly class HeldCount
{
    /**
     * @param  HeldType  $type  What type of thing.
     * @param  int  $count  How many, at least 1.
     * @param  \DateTimeImmutable  $since  When the oldest of those held now was taken or made.
     *
     * @throws \InvalidArgumentException For a count below 1.
     */
    public function __construct(
        public HeldType $type,
        public int $count,
        public \DateTimeImmutable $since,
    ) {
        if ($count < 1) {
            throw new \InvalidArgumentException("A count of what is held is at least 1, not {$count}.");
        }
    }
}
