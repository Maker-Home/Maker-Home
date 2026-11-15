<?php

declare(strict_types=1);

namespace Tests\Unit\Samples;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Fixtures\Samples\SampleClock;
use PHPUnit\Framework\TestCase;

/**
 * The clock the sample set is written under ({@see SampleClock}): it moves Carbon's moment, only ever
 * forward, and is released to the moment Carbon held before, a test's own included.
 */
final class SampleClockTest extends TestCase
{
    #[\Override]
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_it_moves_the_clock_forward_and_gives_back_the_moment_held_before(): void
    {
        $before = CarbonImmutable::parse('2030-06-01 12:00:00', 'UTC');
        Carbon::setTestNow($before);
        $clock = new SampleClock;

        $clock->moveTo(new \DateTimeImmutable('2029-06-01 08:00:00', new \DateTimeZone('UTC')));
        $this->assertSame('2029-06-01 08:00:00', CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'));
        $clock->atLeast(new \DateTimeImmutable('2029-05-01 08:00:00', new \DateTimeZone('UTC')));
        $this->assertSame('2029-06-01 08:00:00', CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'), 'An earlier moment leaves it where it is.');
        $clock->release();

        $this->assertSame($before->format('Y-m-d H:i:s'), CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'));
    }

    public function test_it_refuses_to_move_back(): void
    {
        $clock = new SampleClock;
        $clock->moveTo(new \DateTimeImmutable('2029-06-01 08:00:00'));

        try {
            $this->expectException(\LogicException::class);
            $clock->moveTo(new \DateTimeImmutable('2029-05-31 08:00:00'));
        } finally {
            $clock->release();
            $this->assertFalse(Carbon::hasTestNow(), 'Released to the real time, which it held before.');
        }
    }
}
