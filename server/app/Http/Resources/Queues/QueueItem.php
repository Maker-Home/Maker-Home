<?php

declare(strict_types=1);

namespace App\Http\Resources\Queues;

use App\Enums\Catalogue\QueueKey;
use App\Enums\Queues\QueueRecordType;
use App\Http\Resources\Reference;
use App\Models\People\Person;
use App\Support\Contract\Derived;
use App\Support\Contract\References;
use App\Support\PublicId;
use App\Support\Queues\QueueItemFactsShown;
use App\Support\Queues\QueueItemNoteView;
use App\Support\Queues\QueueItemState;

/**
 * One item of a queue, as the API gives it (docs/design.md QUE-2, SEC-10, R106): the record its fact is
 * about, the person where it is about one, since when the fact has held, who it is assigned to while the
 * assignment counts, and its notes. Its id is the record's id within its queue, but on a queue that counts
 * repeats, where the item is the group of the occurrences of one fault: there its id is the group's, the
 * same at every read, its record is the newest occurrence, and it says what the fault is, how many
 * occurrences it counts, when the newest was, and who last resolved it where it came back. An item about a
 * person is given only to a caller who may see what it tells of them, so the person is always shown; who it
 * is assigned to and who wrote each note are named only to a caller signed in or an integration key. What leads to where the item is
 * worked is given as far as the caller may see it (W-62): an item of security events gives its counts,
 * what they were counted against only to a caller who may see what is limited; a plugin's fault names
 * its plugin to a caller who may see plugins; and a line of the log says whether it is the backup
 * watch's to a caller who may see backups. An item of the queue of offers to teach says what the offer is for, and one of the
 * queue of instructor applications names the course applied for. A payment's item of the queue of payments
 * with no member whose refund for a canceled event was not made says what is owed back and why. An item of
 * the queue of instructor pay says what the line of earnings is: its class, its amount and its status. An
 * item of the queue of listings to post says which event, at which place, and what is due there. An item
 * of the queue out of step with the source says what the source should show of the membership.
 */
final readonly class QueueItem
{
    /**
     * @param  PublicId  $id  The item's id.
     * @param  QueueKey  $queueKey  Its queue.
     * @param  QueueItemRecord  $record  The record its fact is about.
     * @param  ?Reference  $person  The person it is about; null when it is about none. An item about a person is given only to a caller who may see them.
     * @param  \DateTimeInterface  $since  Since when the fact has held. Derived.
     * @param  ?Reference  $assignee  Who it is assigned to, so that two people do not work the same one; null when nobody is, or the caller may not be given the person. An assignment counts only while its assignee can work the queue, and only when it was made after the item's fact began.
     * @param  ?\DateTimeInterface  $assignedAt  Since when it is assigned; null when it is not.
     * @param  list<QueueItemNote>  $notes  Its notes, oldest first.
     * @param  ?QueueItemSecurityEvent  $securityEvent  The counts of an item of security events; null for any other item. Derived.
     * @param  ?PublicId  $pluginId  The plugin a plugin's fault was at; null for any other item, and when the caller may not see plugins.
     * @param  ?bool  $staleBackup  For a line of the log, whether it is the backup watch's report that the backup is stale, which Backups shows; null for any other item, and when the caller may not see backups. Derived.
     * @param  ?QueueItemTeachingOffer  $teachingOffer  For an item of the queue of offers to teach, what the offer is for; null for any other item. Derived.
     * @param  ?QueueItemInstructorApplication  $instructorApplication  For an item of the queue of instructor applications, what the application is for; null for any other item. Derived.
     * @param  ?QueueItemRefundNotMade  $refundNotMade  For a payment's item of the queue of payments with no member whose refund for a canceled event was not made, what is owed back and why; null for any other item. Derived.
     * @param  ?QueueItemInstructorEarning  $instructorEarning  For an item of the queue of instructor pay, what the line of earnings is; null for any other item. Derived.
     * @param  ?QueueItemEventListing  $eventListing  For an item of the queue of listings to post, its event, its place and what is due there; null for any other item. Derived.
     * @param  ?QueueItemSourceRoll  $sourceRoll  For an item of the queue out of step with the source, what the source should show of the membership and the two days compared; null for any other item. Derived.
     * @param  ?QueueItemUnitToClear  $unitToClear  For an item of the queue of expired items, the unit still to be cleared, where it is and the day it was to be cleared by; null for any other item. Derived.
     * @param  ?string  $title  For an item of a queue that counts repeats, what the fault or the event is, from its newest occurrence; null for any other item. Derived.
     * @param  ?int  $count  For an item of a queue that counts repeats, how many occurrences it counts: those since its last resolution, and within the age; null for any other item. Derived.
     * @param  ?\DateTimeInterface  $lastSeenAt  For an item of a queue that counts repeats, when its newest occurrence was; its first is `since`; null for any other item. Derived.
     * @param  ?QueueItemResolution  $lastResolution  For an item of a queue that counts repeats that came back after a resolution, who resolved it last and when; null where it was never resolved, and for any other item. Derived.
     * @param  ?string  $fingerprint  For an item of logged errors, what its lines share, by which listLogEntries lists them; null for any other item.
     */
    public function __construct(
        public PublicId $id,
        public QueueKey $queueKey,
        public QueueItemRecord $record,
        #[References('person')] public ?Reference $person,
        #[Derived] public \DateTimeInterface $since,
        #[References('person')] public ?Reference $assignee,
        public ?\DateTimeInterface $assignedAt,
        public array $notes,
        #[Derived] public ?QueueItemSecurityEvent $securityEvent,
        public ?PublicId $pluginId,
        #[Derived] public ?bool $staleBackup,
        #[Derived] public ?QueueItemTeachingOffer $teachingOffer,
        #[Derived] public ?QueueItemInstructorApplication $instructorApplication,
        #[Derived] public ?QueueItemRefundNotMade $refundNotMade,
        #[Derived] public ?QueueItemInstructorEarning $instructorEarning,
        #[Derived] public ?QueueItemEventListing $eventListing,
        #[Derived] public ?QueueItemSourceRoll $sourceRoll,
        #[Derived] public ?QueueItemUnitToClear $unitToClear,
        #[Derived] public ?string $title,
        #[Derived] public ?int $count,
        #[Derived] public ?\DateTimeInterface $lastSeenAt,
        #[Derived] public ?QueueItemResolution $lastResolution,
        public ?string $fingerprint,
    ) {}

    /**
     * The answer for an item.
     *
     * @param  QueueKey  $queueKey  Its queue.
     * @param  QueueItemState  $state  The item.
     * @param  \Closure(Person): bool  $mentionGiven  Whether the caller is given a mention of a person it is assigned to, who wrote a note or who resolved it.
     * @param  QueueItemFactsShown  $factsShown  Which facts that lead to where it is worked the caller may see.
     */
    public static function of(QueueKey $queueKey, QueueItemState $state, \Closure $mentionGiven, QueueItemFactsShown $factsShown): self
    {
        $fact = $state->fact;
        $person = $fact->person === null ? null : Reference::of($fact->person);
        $assignee = $state->assignee !== null && $mentionGiven($state->assignee) ? Reference::of($state->assignee) : null;
        $group = $fact->group;

        return new self(
            $fact->itemId(),
            $queueKey,
            new QueueItemRecord($fact->type, $fact->recordId),
            $person,
            $fact->since,
            $assignee,
            $state->assignedAt,
            array_map(static fn (QueueItemNoteView $note): QueueItemNote => QueueItemNote::of($note, $mentionGiven), $state->notes),
            $fact->securityEvent === null ? null : QueueItemSecurityEvent::of($fact->securityEvent, $factsShown->subjects),
            $factsShown->plugins ? $fact->pluginId : null,
            $fact->type === QueueRecordType::LogEntry && $factsShown->backups ? $fact->staleBackup : null,
            $queueKey === QueueKey::TeachingOffers && $fact->teachingOffer !== null ? QueueItemTeachingOffer::of($fact->teachingOffer) : null,
            $queueKey === QueueKey::InstructorApplications && $fact->instructorApplication !== null ? QueueItemInstructorApplication::of($fact->instructorApplication) : null,
            $queueKey === QueueKey::PaymentsWithNoMember && $fact->refundNotMade !== null ? QueueItemRefundNotMade::of($fact->refundNotMade) : null,
            $queueKey === QueueKey::InstructorPay && $fact->instructorEarning !== null ? QueueItemInstructorEarning::of($fact->instructorEarning) : null,
            $queueKey === QueueKey::ListingsToPost && $fact->eventListing !== null ? QueueItemEventListing::of($fact->eventListing) : null,
            $queueKey === QueueKey::SourceOutOfStep && $fact->sourceRoll !== null ? QueueItemSourceRoll::of($fact->sourceRoll) : null,
            $queueKey === QueueKey::ExpiredItems && $fact->unitToClear !== null ? QueueItemUnitToClear::of($fact->unitToClear) : null,
            $fact->title,
            $group?->count,
            $group?->lastSeenAt,
            $group?->lastResolution === null ? null : QueueItemResolution::of($group->lastResolution, $mentionGiven),
            $fact->logFingerprint,
        );
    }
}
