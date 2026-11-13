<?php

declare(strict_types=1);

namespace App\Services\IncomingWebhooks;

/**
 * The names of the two locks of one record's calls (docs/design.md OPS-13): one held while a call is
 * stored, so the calls about a record are numbered in the order they commit, and one held while its
 * calls are worked, so one job at a time works them. They are two, so a call is stored and answered at
 * once while a job works the calls before it.
 */
final readonly class IncomingWebhookLocks
{
    /**
     * The lock held while a call about the record is stored.
     *
     * @param  int  $providerRecordId  The provider's record.
     * @param  string  $recordKey  The record.
     */
    public static function arrival(int $providerRecordId, string $recordKey): string
    {
        return 'incomingWebhooks.arrive:'.$providerRecordId.':'.hash('sha256', $recordKey);
    }

    /**
     * The lock held while the record's calls are worked.
     *
     * @param  int  $providerRecordId  The provider's record.
     * @param  string  $recordKey  The record.
     */
    public static function work(int $providerRecordId, string $recordKey): string
    {
        return 'incomingWebhooks.work:'.$providerRecordId.':'.hash('sha256', $recordKey);
    }
}
