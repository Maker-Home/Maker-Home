<?php

declare(strict_types=1);

namespace App\Jobs\IntegrationKeys;

use App\Contracts\SettingsReader;
use App\Services\IntegrationKeys\KeyAddresses;
use App\Services\IntegrationKeys\KeyVolumes;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use Psr\Log\LoggerInterface;

/**
 * Removes the rows of the addresses each key has called from, and its calls from each a day, that are
 * older than the setting keeps them (docs/design.md SEC-28, D154), and never sooner than the alert on
 * volume reads them ({@see KeyVolumes::daysKept()}), so a short keep setting cannot leave a key too little
 * history to be judged. Safe to run twice: a second run finds
 * nothing more to remove. The integration keys part's service provider schedules it daily; it carries
 * no data, so a run is the same whenever it comes. It is not a queued job: the scheduler runs it in the
 * tick.
 */
final readonly class PurgeKeyAddresses
{
    /**
     * Purge.
     *
     * @param  KeyAddresses  $addresses  The rows.
     * @param  SettingsReader  $settings  How many days a row is kept, and the volume's history.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(KeyAddresses $addresses, SettingsReader $settings, LoggerInterface $log): void
    {
        $historyDays = max(IntegrationKeySettings::LEAST_HISTORY_DAYS, $settings->integer(IntegrationKeySettings::VOLUME_HISTORY_DAYS));
        $keepDays = max(1, $settings->integer(IntegrationKeySettings::ADDRESS_KEEP_DAYS), KeyVolumes::daysKept($historyDays));
        $removed = $addresses->purge($keepDays);
        $log->info('Integration key addresses purged', ['removed' => $removed, 'keepDays' => $keepDays]);
    }
}
