<?php

declare(strict_types=1);

namespace App\Jobs\RateLimits;

use App\Contracts\SettingsReader;
use App\Services\RateLimits\SecurityEvents;
use App\Support\RateLimits\RateLimitSettings;
use Psr\Log\LoggerInterface;

/**
 * Removes the security events last counted longer ago than the setting keeps them (docs/design.md
 * SEC-28, AUD-1). The rate limits part's service provider schedules it daily; it carries no data, so a
 * run is the same whenever it comes. It is not a queued job: the scheduler runs it in the tick, so the
 * run row the tick writes is the purge's own, with its real end and its error.
 */
final readonly class PurgeSecurityEvents
{
    /**
     * Purge.
     *
     * @param  SecurityEvents  $events  The security events.
     * @param  SettingsReader  $settings  How many days they are kept.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(SecurityEvents $events, SettingsReader $settings, LoggerInterface $log): void
    {
        $keepDays = $settings->integer(RateLimitSettings::SECURITY_EVENT_KEEP_DAYS);
        $removed = $events->purge($keepDays);
        $log->info('Security events purged', ['removed' => $removed, 'keepDays' => $keepDays]);
    }
}
