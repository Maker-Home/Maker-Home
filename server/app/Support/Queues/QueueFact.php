<?php

declare(strict_types=1);

namespace App\Support\Queues;

use App\Enums\Queues\QueueRecordType;
use App\Models\People\Person;
use App\Support\PublicId;

/**
 * One item of a queue as its reader finds it now (docs/design.md QUE-2, P6): the record the fact is
 * about, the person it is about where it is about one, and since when the fact has held, with what leads
 * a person to where the matter is worked where the record alone does not: the counts a security event
 * holds, the plugin a fault was at, whether a line of the log is the backup watch's report, what an offer
 * to teach is for, the course an instructor application is for, what is owed back of a payment whose refund for a canceled event was not made, what a line of
 * an instructor's earnings is, the event, the place and what is due of a listing to post by hand, and what
 * the import source should show of a membership out of step with it. It is computed when asked and never stored. The record's id is also the item's id within its queue.
 */
final readonly class QueueFact
{
    /**
     * @param  QueueRecordType  $type  What type of record the fact is about.
     * @param  PublicId  $recordId  That record's id.
     * @param  ?Person  $person  The person the item is about; null where it is about none.
     * @param  \DateTimeImmutable  $since  Since when the fact has held, as near as the records say.
     * @param  ?SecurityEventFacts  $securityEvent  What an item of security events holds; null for any other item.
     * @param  ?PublicId  $pluginId  The plugin a plugin's fault was at; null for any other item.
     * @param  bool  $staleBackup  Whether the item is the line the backup watch logged that the backup is stale.
     * @param  ?TeachingOfferFacts  $teachingOffer  What an offer to teach is for (EVT-18); null for any other item.
     * @param  ?InstructorApplicationFacts  $instructorApplication  What an instructor application is for (EVT-41); null for any other item.
     * @param  ?RefundNotMadeFacts  $refundNotMade  What is owed back of a payment whose refund for a canceled event was not made (EVT-8); null for any other item.
     * @param  ?InstructorEarningFacts  $instructorEarning  What a line of an instructor's earnings is (INS-5, INS-6); null for any other item.
     * @param  ?EventListingFacts  $eventListing  The event, the place and what is due of a listing to post by hand (EVT-38); null for any other item.
     * @param  ?SourceRollFacts  $sourceRoll  What the import source should show of a membership out of step with it, and the two days compared (MIG-42); null for any other item.
     * @param  ?UnitToClearFacts  $unitToClear  The unit of an expired holding still to be cleared, and its clear-by day (SVC-15); null for any other item.
     */
    public function __construct(
        public QueueRecordType $type,
        public PublicId $recordId,
        public ?Person $person,
        public \DateTimeImmutable $since,
        public ?SecurityEventFacts $securityEvent = null,
        public ?PublicId $pluginId = null,
        public bool $staleBackup = false,
        public ?TeachingOfferFacts $teachingOffer = null,
        public ?InstructorApplicationFacts $instructorApplication = null,
        public ?RefundNotMadeFacts $refundNotMade = null,
        public ?InstructorEarningFacts $instructorEarning = null,
        public ?EventListingFacts $eventListing = null,
        public ?SourceRollFacts $sourceRoll = null,
        public ?UnitToClearFacts $unitToClear = null,
    ) {}
}
