<?php

declare(strict_types=1);

namespace Tests\Unit\Events;

use App\Support\Events\MeetingSpan;
use App\Support\Events\Spans;
use PHPUnit\Framework\TestCase;

/**
 * The one check of a clash (docs/design.md EVT-25; decision 8 of the plan), over spans of time alone:
 * spans that overlap clash, spans that only touch do not, the spans of one holder never clash with each
 * other, and the first clash is the earliest wanted span's.
 */
final class SpansTest extends TestCase
{
    public function test_overlapping_spans_clash_and_the_clash_names_both(): void
    {
        $held = self::span(10, 12, 7);
        $wanted = self::span(11, 13);

        $this->assertSame([$wanted, $held], Spans::firstClash([$wanted], [$held]));
    }

    public function test_spans_that_only_touch_do_not_clash(): void
    {
        $this->assertNull(Spans::firstClash([self::span(12, 14)], [self::span(10, 12, 7), self::span(14, 15, 8)]));
    }

    public function test_a_span_inside_another_clashes(): void
    {
        $this->assertNotNull(Spans::firstClash([self::span(10, 18)], [self::span(12, 13, 7)]));
    }

    public function test_wanted_spans_of_one_holder_never_clash_and_of_two_holders_do(): void
    {
        $this->assertNull(Spans::firstClash([self::span(10, 12, 1), self::span(11, 13, 1)], []));
        $this->assertNotNull(Spans::firstClash([self::span(10, 12, 1), self::span(11, 13, 2)], []));
    }

    public function test_the_first_clash_is_of_the_earliest_wanted_span(): void
    {
        $early = self::span(8, 9);
        $clash = Spans::firstClash([self::span(20, 21), $early], [self::span(20, 22, 4), self::span(8, 10, 3)]);

        $this->assertSame($early, $clash[0] ?? null);
    }

    public function test_a_span_that_ends_before_it_starts_is_no_span(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        self::span(12, 12);
    }

    /**
     * A span on one day, from one hour to another.
     *
     * @param  int  $from  The first hour.
     * @param  int  $until  The hour it ends.
     * @param  int  $holder  What holds it.
     */
    private static function span(int $from, int $until, int $holder = 0): MeetingSpan
    {
        $day = new \DateTimeImmutable('@0');

        return new MeetingSpan($day->modify("+{$from} hours"), $day->modify("+{$until} hours"), $holder);
    }
}
