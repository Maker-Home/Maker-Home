<?php

declare(strict_types=1);

namespace Tests\Support\Lists;

use App\Contracts\SettingsReader;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;

/**
 * The days a list's preset is checked against, worked out apart from the code that resolves it: today
 * and its neighbours where the organization is, and the first moment of a day there, as a list's bounds
 * are sent.
 */
final readonly class OrganizationDays
{
    /**
     * @param  SettingsReader  $settings  The organization's time zone.
     */
    public function __construct(private SettingsReader $settings) {}

    /**
     * A day some days from today where the organization is, `Y-m-d`.
     *
     * @param  int  $days  How many days on; negative for days before.
     */
    public function day(int $days = 0): string
    {
        return CarbonImmutable::now($this->zone())->startOfDay()->addDays($days)->format('Y-m-d');
    }

    /**
     * The first moment of a day some days from today where the organization is, as a query sends it.
     *
     * @param  int  $days  How many days on; negative for days before.
     */
    public function startOf(int $days = 0): string
    {
        return CarbonImmutable::parse($this->day($days), $this->zone())->format('Y-m-d\TH:i:sP');
    }

    /**
     * The query that bounds a range of moments to some days: from the first moment of the first, up to
     * the first moment of the day after the last.
     *
     * @param  string  $from  The field of the first bound.
     * @param  string  $before  The field of the second.
     * @param  int  $first  The first day, in days from today.
     * @param  int  $last  The last day, in days from today.
     */
    public function moments(string $from, string $before, int $first, int $last): string
    {
        return http_build_query([$from => $this->startOf($first), $before => $this->startOf($last + 1)]);
    }

    /**
     * The organization's time zone.
     */
    private function zone(): string
    {
        return $this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE);
    }
}
