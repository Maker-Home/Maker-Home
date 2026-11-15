<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Support\CarbonClock;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The clock the sample set is written under. The server's clock is Carbon's ({@see CarbonClock}),
 * so the set builds its past as the tests do, by setting Carbon's moment: it is moved back to where the
 * walk begins, then only ever forward, and released to the moment it held before, a test's own included,
 * whatever happens. A move back in time is refused, so no record is written at a moment before the one
 * before it.
 */
final class SampleClock
{
    /** Whether the clock is moved now. */
    private bool $moved = false;

    /** The moment Carbon held before the first move; null for the real time. */
    private ?CarbonInterface $before = null;

    /** The last moment moved to; null before the first. */
    private ?\DateTimeImmutable $last = null;

    /**
     * Move the clock to a moment, no earlier than the last one.
     *
     * @param  \DateTimeImmutable  $moment  The moment.
     *
     * @throws \LogicException When it is before the last moment moved to.
     */
    public function moveTo(\DateTimeImmutable $moment): void
    {
        if ($this->last !== null && $moment < $this->last) {
            throw new \LogicException('The sample clock only moves forward.');
        }
        if (! $this->moved) {
            $this->before = Carbon::getTestNow();
            $this->moved = true;
        }
        Carbon::setTestNow(CarbonImmutable::instance($moment)->utc());
        $this->last = $moment;
    }

    /**
     * Move the clock to a moment, or leave it where it is when that is earlier: for acts that follow one
     * another within a moment.
     *
     * @param  \DateTimeImmutable  $moment  The moment.
     */
    public function atLeast(\DateTimeImmutable $moment): void
    {
        $this->moveTo($this->last !== null && $moment < $this->last ? $this->last : $moment);
    }

    /**
     * Give the clock back the moment it held before the first move.
     */
    public function release(): void
    {
        if ($this->moved) {
            Carbon::setTestNow($this->before);
            $this->moved = false;
            $this->before = null;
            $this->last = null;
        }
    }
}
