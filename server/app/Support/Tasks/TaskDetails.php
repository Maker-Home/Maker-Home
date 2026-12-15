<?php

declare(strict_types=1);

namespace App\Support\Tasks;

use App\Enums\Tasks\TaskRecordType;
use App\Models\People\Person;
use App\Support\PublicId;

/**
 * One task of a task list as its reader finds it now (docs/design.md QUE-2, P6): the record the fact is
 * about, the person it is about where it is about one, and since when the fact has held, with what leads
 * a person to where the matter is worked where the record alone does not: the counts a security event
 * holds, the plugin a fault was at, whether a line of the log is the backup watch's report, what an offer
 * to teach is for, the program an instructor application is for, what is owed back of a payment whose refund for a canceled session was not made, what a person
 * earning is, the session, the place and what is due of a listing to post by hand, and what
 * the import source should show of a membership out of step with it, and the membership of a member whose first
 * term started at the limit without the program, and the record a posting to mend posts. It is computed when asked and never stored. The record's id is also the task's id within its task list,
 * but on a task list that counts repeats, where the task is the group of occurrences of one fingerprint
 * ({@see FaultGroup}): there the record is the newest occurrence, the task's id is the group's, and the task
 * carries its title, the words that say what the fault or the session is.
 */
final readonly class TaskDetails
{
    /**
     * @param  TaskRecordType  $type  What type of record the fact is about.
     * @param  PublicId  $recordId  That record's id.
     * @param  ?Person  $person  The person the task is about; null where it is about none.
     * @param  \DateTimeImmutable  $since  Since when the fact has held, as near as the records say.
     * @param  ?SecurityEventDetails  $securityEvent  What a task of security events holds; null for any other task.
     * @param  ?PublicId  $pluginId  The plugin a plugin's fault was at; null for any other task.
     * @param  bool  $staleBackup  Whether the task is the line the backup watch logged that the backup is stale.
     * @param  ?TeachingOfferDetails  $teachingOffer  What an offer to teach is for (EVT-18); null for any other task.
     * @param  ?InstructorApplicationDetails  $instructorApplication  What an instructor application is for (EVT-41); null for any other task.
     * @param  ?RefundNotMadeDetails  $refundNotMade  What is owed back of a payment whose refund for a canceled session was not made (EVT-8); null for any other task.
     * @param  ?PersonEarningDetails  $personEarning  What a person earning is (INS-5, INS-6); null for any other task.
     * @param  ?SessionListingDetails  $sessionListing  The session, the place and what is due of a listing to post by hand (EVT-38); null for any other task.
     * @param  ?SourceRollDetails  $sourceRoll  What the import source should show of a membership out of step with it, and the two days compared (MIG-42); null for any other task.
     * @param  ?UnitToClearDetails  $unitToClear  The unit of an expired holding still to be cleared, and its clear-by day (SVC-15); null for any other task.
     * @param  ?string  $title  What the fault or the session is, for a task of a task list that counts repeats; null for any other task.
     * @param  ?FaultGroup  $group  The group of occurrences the task is, on a task list that counts repeats; null for any other task.
     * @param  ?FirstTermDetails  $firstTerm  The membership whose first term started at the limit, its plan, the program not completed and the day it started (MEM-24); null for any other task.
     * @param  ?string  $logFingerprint  For a task of logged errors, the fingerprint the stored log keeps with its lines, by which they are listed; null for any other task, and for one of a line kept before lines had fingerprints.
     * @param  ?ViolationReviewDetails  $violationReview  What a task of Violations to review is about (VIO-5); null for any other task.
     * @param  ?ReimbursementRequestDetails  $reimbursementRequest  What a reimbursement request that waits, or is approved paid out and owed, is (PAY-76); null for any other task.
     * @param  ?AccountingPostingDetails  $accountingPosting  The record a posting to mend posts, by its type and id (PAY-15); null for any other task.
     */
    public function __construct(
        public TaskRecordType $type,
        public PublicId $recordId,
        public ?Person $person,
        public \DateTimeImmutable $since,
        public ?SecurityEventDetails $securityEvent = null,
        public ?PublicId $pluginId = null,
        public bool $staleBackup = false,
        public ?TeachingOfferDetails $teachingOffer = null,
        public ?InstructorApplicationDetails $instructorApplication = null,
        public ?RefundNotMadeDetails $refundNotMade = null,
        public ?PersonEarningDetails $personEarning = null,
        public ?SessionListingDetails $sessionListing = null,
        public ?SourceRollDetails $sourceRoll = null,
        public ?UnitToClearDetails $unitToClear = null,
        public ?string $title = null,
        public ?FaultGroup $group = null,
        public ?string $logFingerprint = null,
        public ?FirstTermDetails $firstTerm = null,
        public ?ViolationReviewDetails $violationReview = null,
        public ?ReimbursementRequestDetails $reimbursementRequest = null,
        public ?AccountingPostingDetails $accountingPosting = null,
    ) {}

    /**
     * The task's id within its task list: the group's on a task list that counts repeats, the record's otherwise.
     */
    public function itemId(): PublicId
    {
        return $this->group->id ?? $this->recordId;
    }

    /**
     * What the task list keeps an assignment, a note and a resolution of the task by, beside its task list and its
     * type of record: the fingerprint on a task list that counts repeats, the record's id otherwise.
     */
    public function reference(): string
    {
        return $this->group->fingerprint ?? $this->recordId->value;
    }
}
