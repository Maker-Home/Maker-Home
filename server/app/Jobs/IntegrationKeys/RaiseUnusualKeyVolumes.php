<?php

declare(strict_types=1);

namespace App\Jobs\IntegrationKeys;

use App\Contracts\SettingsReader;
use App\Services\IntegrationKeys\KeyVolumes;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use Psr\Log\LoggerInterface;

/**
 * Counts a security event for each key whose calls on the UTC day just ended were far above its own
 * recent days (docs/design.md SEC-28, PRM-12), once for that key and day; {@see KeyVolumes} judges. Safe
 * to run twice. The integration keys part's service provider schedules it daily; it carries no data. It
 * is not a queued job: the scheduler runs it in the tick.
 */
final readonly class RaiseUnusualKeyVolumes
{
    /**
     * Judge and count.
     *
     * @param  KeyVolumes  $volumes  Judges each key's day.
     * @param  SettingsReader  $settings  The history and the factor.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(KeyVolumes $volumes, SettingsReader $settings, LoggerInterface $log): void
    {
        $historyDays = max(IntegrationKeySettings::LEAST_HISTORY_DAYS, $settings->integer(IntegrationKeySettings::VOLUME_HISTORY_DAYS));
        $factor = max(IntegrationKeySettings::LEAST_VOLUME_FACTOR, $settings->integer(IntegrationKeySettings::VOLUME_FACTOR));
        $raised = $volumes->raise($historyDays, $factor);
        $context = ['raised' => $raised, 'historyDays' => $historyDays, 'factor' => $factor];
        if ($raised > 0) {
            $log->warning('Integration keys far above their usual volume', $context);

            return;
        }
        $log->info('Integration key volumes judged', $context);
    }
}
