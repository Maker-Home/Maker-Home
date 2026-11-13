<?php

declare(strict_types=1);

namespace App\Jobs\IncomingWebhooks;

use App\Contracts\SettingsReader;
use App\Services\IncomingWebhooks\IncomingWebhookRows;
use App\Support\IncomingWebhooks\IncomingWebhookSettings;
use Psr\Log\LoggerInterface;

/**
 * Removes the incoming calls that are done with, refused or processed, older than the setting keeps them
 * (docs/design.md OPS-13, AUD-1); a call that waits or has failed stays. The incoming webhooks part's
 * service provider schedules it daily; it carries no data, so a run is the same whenever it comes. It is
 * not a queued job: the scheduler runs it in the tick, so the run row the tick writes is the purge's own.
 */
final readonly class PurgeIncomingWebhooks
{
    /**
     * Purge.
     *
     * @param  IncomingWebhookRows  $rows  The webhook queue.
     * @param  SettingsReader  $settings  How many days a call is kept.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(IncomingWebhookRows $rows, SettingsReader $settings, LoggerInterface $log): void
    {
        $keepDays = $settings->integer(IncomingWebhookSettings::KEEP_DAYS);
        $removed = $rows->purge($keepDays);
        $log->info('Incoming calls purged', ['removed' => $removed, 'keepDays' => $keepDays]);
    }
}
