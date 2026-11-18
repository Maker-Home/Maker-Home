<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Support\Database\BulkEnd;
use App\Support\Database\BulkEndResult;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * What ending many rows at once adds up to, and the moment a row is ended at.
 */
final class BulkEndResultTest extends TestCase
{
    public function test_adding_results_keeps_every_chunks_count_and_every_refusal_in_order(): void
    {
        $first = new BulkEndResult(3, [['table' => 'sign_in_links', 'id' => 7]]);
        $second = new BulkEndResult(0, []);
        $third = new BulkEndResult(2, [['table' => 'sign_in_links', 'id' => 9], ['table' => 'badge_enrollments', 'id' => 4]]);

        $sum = $first->plus($second)->plus($third);

        $this->assertSame(5, $sum->ended);
        $this->assertSame([['table' => 'sign_in_links', 'id' => 7], ['table' => 'sign_in_links', 'id' => 9], ['table' => 'badge_enrollments', 'id' => 4]], $sum->refused);
        $this->assertSame([['table' => 'sign_in_links', 'id' => 7]], $first->refused, 'Adding changes neither result added.');
    }

    public function test_a_row_is_ended_at_now_or_at_its_own_moment_where_that_is_later(): void
    {
        $now = CarbonImmutable::now('UTC');

        $this->assertSame($now, BulkEnd::at($now, $now->subMinute()));
        $this->assertEquals($now->addHour(), BulkEnd::at($now, $now->addHour()));
    }
}
