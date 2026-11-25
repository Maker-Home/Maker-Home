<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Support\Database\UnionInChunks;
use PHPUnit\Framework\TestCase;

/**
 * How many queries joined by UNION ALL are sent in one statement: as many as fit under the bound on
 * values, in order, and a query larger than the bound on its own.
 */
final class UnionInChunksTest extends TestCase
{
    public function test_queries_are_sent_in_order_in_runs_that_bind_no_more_than_the_bound(): void
    {
        $this->assertSame([[0, 1, 2]], UnionInChunks::runs([3, 3, 4], 10), 'Queries that fit go in one statement.');
        $this->assertSame([[0, 1], [2, 3], [4]], UnionInChunks::runs([4, 6, 7, 3, 2], 10));
        $this->assertSame([[0], [1], [2, 3]], UnionInChunks::runs([4, 12, 5, 5], 10), 'A query larger than the bound goes alone.');
        $this->assertSame([], UnionInChunks::runs([], 10));
    }
}
