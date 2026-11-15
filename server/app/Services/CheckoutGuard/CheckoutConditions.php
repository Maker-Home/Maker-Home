<?php

declare(strict_types=1);

namespace App\Services\CheckoutGuard;

use App\Contracts\SettingsReader;
use App\Enums\CheckoutGuard\CheckoutGuardSource;
use App\Enums\CheckoutGuard\CheckoutGuardState;
use App\Models\CheckoutGuard\CheckoutPause;
use App\Support\CheckoutGuard\CheckoutCondition;
use App\Support\CheckoutGuard\CheckoutGuardSettings;
use App\Support\CheckoutGuard\CountedSource;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * The one reader of how public checkout stands for everybody (docs/design.md SEC-12, SEC-15), derived
 * each time from the pause that holds and the count of every public form together; nothing about it is
 * stored. Paused while a pause holds. Otherwise open while the declines of every public form together in
 * the window are under the challenge's number. At or past it, asking a challenge where a challenge can be
 * had; where none can, the count is taken from the last resume instead, so an admin's resume opens
 * checkout, and at the number again checkout is closed, which the guard records as a pause. While the
 * guard's tables cannot be read it is paused, since a guard that cannot tell refuses.
 *
 * One source's own count never acts here: it holds that source alone, in the guard. This also gives the
 * numbers and the window as the guard applies them, so the guard, its alerts and its list read them in
 * one place: the challenge's number counts only above one source's, and the pause's only above the
 * challenge's.
 */
final readonly class CheckoutConditions
{
    /**
     * @param  CheckoutPauses  $pauses  The pause that holds, and the last resume.
     * @param  CheckoutAttemptCounts  $counts  The declines.
     * @param  CheckoutChallenges  $challenges  Whether a challenge can be had.
     * @param  SettingsReader  $settings  The numbers and the window.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private CheckoutPauses $pauses,
        private CheckoutAttemptCounts $counts,
        private CheckoutChallenges $challenges,
        private SettingsReader $settings,
        private ClockInterface $clock,
    ) {}

    /**
     * How public checkout stands now.
     */
    public function now(): CheckoutCondition
    {
        $pause = $this->pauses->current();
        if ($pause !== null) {
            return new CheckoutCondition(CheckoutGuardState::Paused, $pause instanceof CheckoutPause ? $pause : null);
        }
        $at = $this->moment();
        $inWindow = $this->allDeclines($this->windowStart($at));
        if ($inWindow === null) {
            return new CheckoutCondition(CheckoutGuardState::Paused);
        }
        if ($inWindow < $this->challengeDeclines()) {
            return new CheckoutCondition(CheckoutGuardState::Open);
        }
        if ($this->challenges->canAsk()) {
            return new CheckoutCondition(CheckoutGuardState::Challenged);
        }
        $sinceResumed = $this->allDeclines($this->countFrom($at));
        if ($sinceResumed === null) {
            return new CheckoutCondition(CheckoutGuardState::Paused);
        }

        return $sinceResumed < $this->challengeDeclines()
            ? new CheckoutCondition(CheckoutGuardState::Open)
            : new CheckoutCondition(CheckoutGuardState::Paused, null, $sinceResumed);
    }

    /**
     * The declines of every public form together counted in the minutes from one on.
     *
     * @param  CarbonImmutable  $since  The first minute counted.
     * @return ?int Null while the counts cannot be read.
     */
    public function allDeclines(CarbonImmutable $since): ?int
    {
        $totals = $this->counts->totalsOf([self::allTogether()], $since);

        return $totals === null ? null : $totals[0]->declines;
    }

    /**
     * The first minute counted toward a new pause or closing at a moment: the window's first, or, where
     * checkout was resumed within the window, the minute of the resume. A decline in that minute counts,
     * since no public checkout started in it while paused; only a pause that began and ended in one minute
     * counts from the minute after.
     *
     * @param  CarbonImmutable  $at  The moment.
     */
    public function countFrom(CarbonImmutable $at): CarbonImmutable
    {
        $windowStart = $this->windowStart($at);
        $last = $this->pauses->lastResumed();
        if ($last === null || $last->resumed_at === null) {
            return $windowStart;
        }
        $resumeMinute = $last->resumed_at->utc()->startOfMinute();
        $from = $last->paused_at->utc()->lessThan($resumeMinute) ? $resumeMinute : $resumeMinute->addMinute();

        return $from->greaterThan($windowStart) ? $from : $windowStart;
    }

    /**
     * The number for one source: its declines in the window at which its own checkouts are refused.
     */
    public function sourceDeclines(): int
    {
        return max(1, $this->settings->integer(CheckoutGuardSettings::SOURCE_DECLINES));
    }

    /**
     * The checkouts one source may start in the window before its own are refused.
     */
    public function sourceStarts(): int
    {
        return max(1, $this->settings->integer(CheckoutGuardSettings::SOURCE_STARTS));
    }

    /**
     * The challenge's number as it is applied: the declines of every public form together in the window
     * that put a challenge on every public checkout; never at or below the number for one source.
     */
    public function challengeDeclines(): int
    {
        return max($this->sourceDeclines() + 1, $this->settings->integer(CheckoutGuardSettings::CHALLENGE_DECLINES));
    }

    /**
     * The pause's number as it is applied: the declines of every public form together in the window since
     * checkout was last resumed that pause public checkout; never at or below the challenge's.
     */
    public function pauseDeclines(): int
    {
        return max($this->challengeDeclines() + 1, $this->settings->integer(CheckoutGuardSettings::PAUSE_DECLINES));
    }

    /**
     * The minutes of the window.
     */
    public function windowMinutes(): int
    {
        return max(1, $this->settings->integer(CheckoutGuardSettings::WINDOW_MINUTES));
    }

    /**
     * The first minute of the window that ends at a moment: the window is the minute the moment is in
     * and the minutes before it, as many as the setting gives in all.
     *
     * @param  CarbonImmutable  $at  The moment.
     */
    public function windowStart(CarbonImmutable $at): CarbonImmutable
    {
        return $at->utc()->startOfMinute()->subMinutes($this->windowMinutes() - 1);
    }

    /**
     * The first minute of the window a list of the guard reads from at a moment: the window's, or, while
     * a pause the guard made by itself holds, the first minute of the window in which it began, so the
     * sources that made it can still be found however late an admin comes.
     *
     * @param  CarbonImmutable  $at  The moment.
     */
    public function listedFrom(CarbonImmutable $at): CarbonImmutable
    {
        $windowStart = $this->windowStart($at);
        $holding = $this->pauses->current();
        if (! $holding instanceof CheckoutPause || ! $holding->cause->byTheGuard()) {
            return $windowStart;
        }
        $began = $this->windowStart($holding->paused_at);

        return $began->lessThan($windowStart) ? $began : $windowStart;
    }

    /**
     * The count of every public form together, as a source.
     */
    public static function allTogether(): CountedSource
    {
        return new CountedSource(CheckoutGuardSource::AllTogether, CheckoutGuardSource::ALL_TOGETHER_KEY);
    }

    /**
     * The time now, in UTC.
     */
    private function moment(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
