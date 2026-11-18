<?php

declare(strict_types=1);

namespace App\Support\Database;

/**
 * What ending many rows at once did ({@see BulkEnd}): how many it ended, and each row the database
 * refused, by its table and its row key, which is never a secret.
 */
final readonly class BulkEndResult
{
    /**
     * @param  int  $ended  How many rows were ended.
     * @param  list<array{table: string, id: int}>  $refused  Each row the database refused, in the order met.
     */
    public function __construct(
        public int $ended = 0,
        public array $refused = [],
    ) {}

    /**
     * This result and another, added together.
     *
     * @param  self  $other  The other.
     */
    public function plus(self $other): self
    {
        return new self($this->ended + $other->ended, [...$this->refused, ...$other->refused]);
    }
}
