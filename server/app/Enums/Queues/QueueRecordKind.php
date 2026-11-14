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

    // The recovery part.

    /** A case of a failed payment (PAY-22). */
    case RecoveryCase = 'recoveryCase';

    /** A request that a member save a payment method (PAY-49, MIG-5). */
    case MethodRequest = 'methodRequest';

    // The memberships part.

    /** A membership. */
    case Membership = 'membership';

    // The services part.

    /** A holding of an extra service (SVC-12). */
    case ServiceHolding = 'serviceHolding';

    // The payment reports part.

    /** A dispute of a payment (PAY-11). */
    case Dispute = 'dispute';

    // The legacy subscriptions part.

    /** A payment that arrived for no member on record (PAY-54). */
    case HeldPayment = 'heldPayment';

    // The ledger part.

    /** A credit in a payer's favor, awaiting a decision. */
    case Credit = 'credit';
}
