<?php

declare(strict_types=1);

namespace Tests\Unit\PaymentReports;

use App\Support\PaymentReports\PaidOfLines;
use PHPUnit\Framework\TestCase;

/**
 * What each payment paid of each line, as a refund reads it (docs/design.md PAY-10, PAY-42): a payment's
 * allocations to one line are summed, and what a void gave back of the line comes off that sum once, not
 * once for each allocation; another payment's and another line's figures stay their own.
 */
final class PaidOfLinesTest extends TestCase
{
    public function test_a_voids_credit_comes_off_two_allocations_to_one_line_once(): void
    {
        $paid = PaidOfLines::of([
            ['payment' => 1, 'line' => 10, 'amount' => 600],
            ['payment' => 1, 'line' => 11, 'amount' => 500],
            ['payment' => 1, 'line' => 10, 'amount' => 400],
            ['payment' => 2, 'line' => 10, 'amount' => 300],
        ], [1 => [10 => 250], 2 => [11 => 100]]);

        $this->assertSame([1 => [10 => 750, 11 => 500], 2 => [10 => 300]], $paid);
    }

    public function test_nothing_given_back_leaves_the_sum_of_the_allocations(): void
    {
        $this->assertSame([3 => [12 => 900]], PaidOfLines::of([['payment' => 3, 'line' => 12, 'amount' => 450], ['payment' => 3, 'line' => 12, 'amount' => 450]], []));
        $this->assertSame([], PaidOfLines::of([], [1 => [10 => 250]]));
    }
}
