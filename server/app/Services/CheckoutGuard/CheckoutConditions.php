<?php

declare(strict_types=1);

namespace App\Services\CheckoutGuard;

use App\Contracts\SettingsReader;
use App\Enums\CheckoutGuard\CheckoutGuardState;
use App\Models\CheckoutGuard\CheckoutPause;
use App\Support\CheckoutGuard\CheckoutCondition;
use App\Support\CheckoutGuard\CheckoutGuardSettings;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * The one reader of how public checkout stands (docs/design.md SEC-12, SEC-15), derived each time from
 * the pause that holds and the counts: paused while a pause holds; otherwise asking a challenge while any
 * one source has the first number of declines in the window; otherwise open. Nothing about it is stored.
 * While the guard's tables cannot be read it is paused, since a guard that cannot tell refuses.
 *
 * It also gives the two numbers and the window as the guard applies them, so the guard and its alerts
 * read them in one place: the pause's number counts only above the challenge's, so a challenge is always
 * asked first.
 */
final readonly class CheckoutConditions
{
    /**
     * @param  CheckoutPauses  $pauses  The pause that holds.
     * @param  CheckoutAttemptCounts  $counts  The declines.
     * @param  SettingsReader  $settings  The numbers and the window.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private CheckoutPauses $pauses,
        private CheckoutAttemptCounts $counts,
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
        $reached = $this->counts->anyReached($this->challengeDeclines(), $this->windowStart($this->moment()));

        return match ($reached) {
            null => new CheckoutCondition(CheckoutGuardState::Paused),
            true => new CheckoutCondition(CheckoutGuardState::Challenged),
            false => new CheckoutCondition(CheckoutGuardState::Open),
        };
    }

    /**
     * The first number: the declines of one source in the window that put a challenge on every checkout.
     */
    public function challengeDeclines(): int
    {
        return max(1, $this->settings->integer(CheckoutGuardSettings::CHALLENGE_DECLINES));
    }

    /**
     * The second number as it is applied: the declines of one source since checkout was last resumed, in
     * the window, that pause public checkout; never at or below the first.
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
     * The time now, in UTC.
     */
    private function moment(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
