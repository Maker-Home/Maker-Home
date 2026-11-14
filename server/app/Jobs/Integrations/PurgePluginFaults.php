<?php

declare(strict_types=1);

namespace App\Jobs\Integrations;

use App\Contracts\SettingsReader;
use App\Services\Integrations\PluginFaults;
use App\Support\Integrations\IntegrationSettings;
use Psr\Log\LoggerInterface;

/**
 * Removes the plugins' faults older than the setting keeps them (docs/design.md INT-11, AUD-1). The
 * integrations part's service provider schedules it daily; it carries no data, so a run is the same
 * whenever it comes. It is not a queued job: the scheduler runs it in the tick, so the run row the tick
 * writes is the purge's own.
 */
final readonly class PurgePluginFaults
{
    /**
     * Purge.
     *
     * @param  PluginFaults  $faults  The faults.
     * @param  SettingsReader  $settings  How many days they are kept.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(PluginFaults $faults, SettingsReader $settings, LoggerInterface $log): void
    {
        $keepDays = $settings->integer(IntegrationSettings::FAULT_KEEP_DAYS);
        $removed = $faults->purge($keepDays);
        $log->info('Plugin faults purged', ['removed' => $removed, 'keepDays' => $keepDays]);
    }
}
