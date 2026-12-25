<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin\Home;

use App\ApiClient\Metric;
use App\ApiClient\MetricUnit;
use App\Support\Admin\Home\MetricShown;
use PHPUnit\Framework\TestCase;

/**
 * A metric reads as a count with a comma between thousands, a whole percent, money with its currency's sign, or "more
 * than" where a count stopped at its ceiling.
 */
final class MetricShownTest extends TestCase
{
    public function test_a_count_reads_with_a_comma_between_thousands(): void
    {
        $this->assertSame('1,412', MetricShown::of(self::metric(MetricUnit::Count, 1412)));
    }

    public function test_a_part_of_a_whole_reads_as_a_whole_percent(): void
    {
        $this->assertSame('82%', MetricShown::of(self::metric(MetricUnit::Count, 74, total: 90)));
        $this->assertSame('0%', MetricShown::of(self::metric(MetricUnit::Count, 0, total: 90)));
    }

    public function test_money_reads_with_its_currency_s_sign(): void
    {
        $this->assertSame('$8,420.00', MetricShown::of(self::metric(MetricUnit::Money, 842000, 'USD')));
    }

    public function test_a_count_that_stopped_at_its_ceiling_reads_more_than(): void
    {
        $this->assertSame('More than 10,000', MetricShown::of(self::metric(MetricUnit::Count, 10000, more: true)));
    }

    /**
     * A metric as the client reads it.
     *
     * @param  MetricUnit  $unit  How its value is read.
     * @param  int  $value  Its value.
     * @param  ?string  $currency  Its currency, for money.
     * @param  ?int  $total  The whole it is a part of.
     * @param  bool  $more  Whether the counting stopped at its ceiling.
     */
    private static function metric(MetricUnit $unit, int $value, ?string $currency = null, ?int $total = null, bool $more = false): Metric
    {
        return new Metric('sample', '"r3cef42c204899e95b425982c1f36cef3"', 'Sample', 'A sample.', $unit, $value, $currency, $total, null, null, null, $more);
    }
}
