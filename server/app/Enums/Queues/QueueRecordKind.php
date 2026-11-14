<?php

declare(strict_types=1);

namespace App\Enums\Queues;

/**
 * What kind of record a queue item's fact is about (the contract's `queueItem.record.kind`): the record
 * a person opens to work the item. A note or a take on an item is kept by the queue, this kind and the
 * record's id.
 */
enum QueueRecordKind: string
{
    /** A person on record. */
    case Person = 'person';

    /** An integration key. */
    case IntegrationKey = 'integrationKey';

    /** An item of the job queue. */
    case JobQueueItem = 'jobQueueItem';

    /** One run of a scheduled job. */
    case ScheduledJobRun = 'scheduledJobRun';

    /** One delivery of a hook to an outgoing webhook. */
    case WebhookDelivery = 'webhookDelivery';

    /** One fault of a provider. */
    case ProviderFault = 'providerFault';

    /** One error line of the stored log (LOG-4, LOG-5). */
    case LogEntry = 'logEntry';

    /** One count of the security events that reached its kind's number (SEC-28). */
    case SecurityEvent = 'securityEvent';
}
