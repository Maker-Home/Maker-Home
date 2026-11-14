<?php

declare(strict_types=1);

namespace App\Services\IncomingWebhooks;

/**
 * The names of the two locks of one record's calls (docs/design.md OPS-13): one held while a call is
 * stored, so the calls about a record are numbered in the order they commit, and one held while its
 * calls are worked, so one job at a time works them. They are two, so a call is stored and answered at
 * once while a job works the calls before it. A third, of a plugin, is held while a try that could not
 * reach a call's sender is counted, so the plugin's calls that wait for their sender raise one error.
 */
final readonly class IncomingWebhookLocks
{
    /**
     * The lock held while a call about the record is stored.
     *
     * @param  int  $pluginRecordId  The plugin's record.
     * @param  string  $recordKey  The record.
     */
    public static function arrival(int $pluginRecordId, string $recordKey): string
    {
        return 'incomingWebhooks.arrive:'.$pluginRecordId.':'.hash('sha256', $recordKey);
    }

    /**
     * The lock held while the record's calls are worked.
     *
     * @param  int  $pluginRecordId  The plugin's record.
     * @param  string  $recordKey  The record.
     */
    public static function work(int $pluginRecordId, string $recordKey): string
    {
        return 'incomingWebhooks.work:'.$pluginRecordId.':'.hash('sha256', $recordKey);
    }

    /**
     * The lock held while a try that could not reach the sender of one of a plugin's calls is counted.
     *
     * @param  int  $pluginRecordId  The plugin's record.
     */
    public static function senderOutage(int $pluginRecordId): string
    {
        return 'incomingWebhooks.senderOutage:'.$pluginRecordId;
    }
}
