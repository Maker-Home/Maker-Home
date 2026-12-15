<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\SettingsReader;
use App\Services\Sessions\SessionDays;
use App\Support\NoShows\NoShowSettings;

/**
 * How long a block from registering runs (docs/design.md EVT-21): the days the setting gives the step of
 * the no-show that called for it, and its end, the start of the organization's day that many days after
 * today. An approval writes them, and a block that waits shows what an approval would write now.
 */
final readonly class RegistrationBlockTerms
{
    /**
     * @param  SettingsReader  $settings  The block's days by step.
     * @param  SessionDays  $days  The moment now and the organization's days.
     */
    public function __construct(
        private SettingsReader $settings,
        private SessionDays $days,
    ) {}

    /**
     * The days a block runs for a no-show at a step; null for a step that calls for no block.
     *
     * @param  ?int  $step  The no-show's step; null for one that no longer counts.
     */
    public function daysOf(?int $step): ?int
    {
        return $step === null || $step < 2 ? null : NoShowSettings::blockDays($this->settings->structured(NoShowSettings::BLOCK_DAYS), $step);
    }

    /**
     * When a block approved now for some days ends: the start of the organization's day that many days
     * after today.
     *
     * @param  int  $days  The days.
     */
    public function endAfter(int $days): \DateTimeImmutable
    {
        return $this->days->startOf(SessionDays::daysAfter($this->days->dayOf($this->days->now()), $days));
    }

    /**
     * The moment now.
     */
    public function now(): \DateTimeImmutable
    {
        return $this->days->now();
    }
}
