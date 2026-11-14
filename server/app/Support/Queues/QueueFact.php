<?php

declare(strict_types=1);

namespace App\Support\Queues;

use App\Enums\Queues\QueueRecordKind;
use App\Models\People\Person;
use App\Support\PublicId;

/**
 * One item of a queue as its reader finds it now (docs/design.md QUE-2, P6): the record the fact is
 * about, the person it is about where it is about one, and since when the fact has held, with what leads
 * a person to where the matter is worked where the record alone does not: the counts a security event
 * holds, the provider a fault was at, and whether a line of the log is the backup watch's report. It is
 * computed when asked and never stored. The record's id is also the item's id within its queue.
 */
final readonly class QueueFact
{
    /**
     * @param  QueueRecordKind  $kind  What kind of record the fact is about.
     * @param  PublicId  $recordId  That record's id.
     * @param  ?Person  $person  The person the item is about; null where it is about none.
     * @param  \DateTimeImmutable  $since  Since when the fact has held, as near as the records say.
     * @param  ?SecurityEventFacts  $securityEvent  What an item of security events holds; null for any other item.
     * @param  ?PublicId  $providerId  The provider a provider's fault was at; null for any other item.
     * @param  bool  $staleBackup  Whether the item is the line the backup watch logged that the backup is stale.
     */
    public function __construct(
        public QueueRecordKind $kind,
        public PublicId $recordId,
        public ?Person $person,
        public \DateTimeImmutable $since,
        public ?SecurityEventFacts $securityEvent = null,
        public ?PublicId $providerId = null,
        public bool $staleBackup = false,
    ) {}
}
