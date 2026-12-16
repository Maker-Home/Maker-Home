<?php

declare(strict_types=1);

namespace App\Support;

use App\Contracts\RandomSource;

/**
 * Makes new public ids from the system's random source: the one maker of ids, for records, audit entries, log
 * lines, deliveries, queue items and request ids alike (docs/codingStandards.md, Database and data).
 *
 * No draw is checked against the ids already kept. The unique index on each table's `public_id` is the one
 * guard: a draw that a row already carries fails that one write, which is repeated.
 */
final readonly class PublicIdGenerator
{
    /**
     * @param  RandomSource  $random  Where the random bytes come from.
     */
    public function __construct(private RandomSource $random) {}

    /**
     * A new id.
     */
    public function next(): PublicId
    {
        return PublicId::fromStream(fn (int $count): string => $this->random->bytes($count));
    }
}
