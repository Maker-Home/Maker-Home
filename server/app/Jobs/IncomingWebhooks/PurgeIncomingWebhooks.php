<?php

declare(strict_types=1);

namespace App\Jobs\IncomingWebhooks;

use App\Contracts\SettingsReader;
use App\Services\IncomingWebhooks\IncomingWebhookRows;
use App\Services\Integrations\PluginRegistry;
use App\Support\IncomingWebhooks\IncomingWebhookSettings;
use Psr\Log\LoggerInterface;

/**
 * Purges the incoming calls that are done with, refused or processed, older than the setting keeps them
 * whole (docs/design.md OPS-13, AUD-1, R205): a call that names no sender's id is removed, and one that
 * names one has its body and headers cleared, its row kept with its plugin and that id for the days a
 * sender's id is kept; a call that waits or has failed stays. The days a sender's id is kept are never
 * fewer than the longest any installed receiver says its sender may send a call again, so a sender's late
 * retry is still known after the call's body is gone. The incoming webhooks part's service provider
 * schedules it daily; it carries no data, so a run is the same whenever it comes. It is not a queued
 * job: the scheduler runs it in the tick, so the run row the tick writes is the purge's own.
 */
final readonly class PurgeIncomingWebhooks
{
    /**
     * Purge.
     *
     * @param  IncomingWebhookRows  $rows  The webhook queue.
     * @param  SettingsReader  $settings  How many days a call and a sender's id are kept.
     * @param  PluginRegistry  $registry  The installed plugins, each saying how long its sender sends a call again.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(IncomingWebhookRows $rows, SettingsReader $settings, PluginRegistry $registry, LoggerInterface $log): void
    {
        $keepDays = $settings->integer(IncomingWebhookSettings::KEEP_DAYS);
        $senderIdKeepDays = self::senderIdKeepDays($settings->integer(IncomingWebhookSettings::SENDER_ID_KEEP_DAYS), $registry);
        $purged = $rows->purge($keepDays, $senderIdKeepDays);
        $log->info('Incoming calls purged', ['purged' => $purged, 'keepDays' => $keepDays, 'senderIdKeepDays' => $senderIdKeepDays]);
    }

    /**
     * The days a sender's id is kept: the setting, held above the longest any installed receiver says
     * its sender may send a call again.
     *
     * @param  int  $setting  The setting's value.
     * @param  PluginRegistry  $registry  The installed plugins.
     */
    public static function senderIdKeepDays(int $setting, PluginRegistry $registry): int
    {
        $longest = 0;
        foreach ($registry->installed() as $plugin) {
            $longest = max($longest, $plugin->manifest->webhookResendDays ?? 0);
        }

        return max($setting, $longest + 1);
    }
}
