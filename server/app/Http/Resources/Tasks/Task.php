<?php

declare(strict_types=1);

namespace App\Http\Resources\Tasks;

use App\Enums\Catalogue\TaskListKey;
use App\Enums\Tasks\TaskRecordType;
use App\Http\Resources\Reference;
use App\Models\People\Person;
use App\Support\Contract\Derived;
use App\Support\Contract\References;
use App\Support\PublicId;
use App\Support\Tasks\TaskDetailsShown;
use App\Support\Tasks\TaskNoteView;
use App\Support\Tasks\TaskState;

/**
 * One task of a task list, as the API gives it (docs/design.md QUE-2, SEC-10, R106): the record its fact is
 * about, the person where it is about one, since when the fact has held, who it is assigned to while the
 * assignment counts, and its notes. Its id is the record's id within its task list, but on a task list that counts
 * repeats, where the task is the group of the occurrences of one fault: there its id is the group's, the
 * same at every read, its record is the newest occurrence, and it says what the fault is, how many
 * occurrences it counts, when the newest was, and who last resolved it where it came back. A task about a
 * person is given only to a caller who may see what it tells of them, so the person is always shown; who it
 * is assigned to and who wrote each note are named only to a caller signed in or an integration key. What leads to where the task is
 * worked is given as far as the caller may see it (W-62): a task of security events gives its counts,
 * what they were counted against only to a caller who may see what is limited; a plugin's fault names
 * its plugin to a caller who may see plugins; and a line of the log says whether it is the backup
 * watch's to a caller who may see backups. A task of the task list of offers to teach says what the offer is for, and one of the
 * task list of instructor applications names the program applied for. A payment's task of the task list of payments
 * with no member whose refund for a canceled session was not made says what is owed back and why. A task of
 * the task list of instructor pay says what the line of earnings is: its session, its amount and its status. A
 * task of the task list Reimbursements says what the request is: its session where it names one, the amount,
 * what it was for and whether it waits or is owed. A task of the list Accounting postings says the type and the id of the
 * record its posting posts. An
 * task of the task list of listings to post says which session, at which place, and what is due there. A task
 * of the task list out of step with the source says what the source should show of the membership.
 */
final readonly class Task
{
    /**
     * @param  PublicId  $id  The task's id.
     * @param  TaskListKey  $taskListKey  Its task list.
     * @param  TaskRecord  $record  The record its fact is about.
     * @param  ?Reference  $person  The person it is about; null when it is about none. A task about a person is given only to a caller who may see them.
     * @param  \DateTimeInterface  $since  Since when the fact has held. Derived.
     * @param  ?Reference  $assignee  Who it is assigned to, so that two people do not work the same one; null when nobody is, or the caller may not be given the person. An assignment counts only while its assignee can work the task list, and only when it was made after the task's fact began.
     * @param  ?\DateTimeInterface  $assignedAt  Since when it is assigned; null when it is not.
     * @param  list<TaskNote>  $notes  Its notes, oldest first.
     * @param  ?TaskSecurityEvent  $securityEvent  The counts of a task of security events; null for any other task. Derived.
     * @param  ?PublicId  $pluginId  The plugin a plugin's fault was at; null for any other task, and when the caller may not see plugins.
     * @param  ?bool  $staleBackup  For a line of the log, whether it is the backup watch's report that the backup is stale, which Backups shows; null for any other task, and when the caller may not see backups. Derived.
     * @param  ?TaskTeachingOffer  $teachingOffer  For a task of the list of offers to teach, what the offer is for; null for any other task. Derived.
     * @param  ?TaskInstructorApplication  $instructorApplication  For a task of the list of instructor applications, what the application is for; null for any other task. Derived.
     * @param  ?TaskRefundNotMade  $refundNotMade  For a payment's task of the task list of payments with no member whose refund for a canceled session was not made, what is owed back and why; null for any other task. Derived.
     * @param  ?TaskPersonEarning  $personEarning  For a task of the list of instructor pay, what the line of earnings is; null for any other task. Derived.
     * @param  ?TaskSessionListing  $sessionListing  For a task of the list of listings to post, its session, its place and what is due there; null for any other task. Derived.
     * @param  ?TaskSourceRoll  $sourceRoll  For a task of the list out of step with the source, what the source should show of the membership and the two days compared; null for any other task. Derived.
     * @param  ?TaskUnitToClear  $unitToClear  For a task of the list of expired tasks, the unit still to be cleared, where it is and the day it was to be cleared by; null for any other task. Derived.
     * @param  ?string  $title  For a task of a task list that counts repeats, what the fault or the event is, from its newest occurrence; null for any other task. Derived.
     * @param  ?int  $count  For a task of a task list that counts repeats, how many occurrences it counts: those since its last resolution, and within the age; null for any other task. Derived.
     * @param  ?\DateTimeInterface  $lastSeenAt  For a task of a task list that counts repeats, when its newest occurrence was; its first is `since`; null for any other task. Derived.
     * @param  ?TaskResolution  $lastResolution  For a task of a task list that counts repeats that came back after a resolution, who resolved it last and when; null where it was never resolved, and for any other task. Derived.
     * @param  ?string  $fingerprint  For a task of logged errors, what its lines share, by which listLogEntries lists them; null for any other task.
     * @param  ?TaskFirstTerm  $firstTerm  For a task of the list of members without access yet, the membership whose first term started at the limit, its plan, the program not completed and the day the term started (MEM-24); null for any other task. Derived.
     * @param  ?TaskViolationReview  $violationReview  For a task of Violations to review, the person's points, the threshold reached and their newest counting violation's type and moment; null for any other task. Derived.
     * @param  ?TaskReimbursementRequest  $reimbursementRequest  For a reimbursement request's task of the list Reimbursements, its session, the amount, what it was for and where it stands; null for any other task. Derived.
     * @param  ?TaskAccountingPosting  $accountingPosting  For a task of the list Accounting postings, the type and the id of the record its posting posts, by which listAccountingPostings lists that posting; null for any other task. Derived.
     */
    public function __construct(
        public PublicId $id,
        public TaskListKey $taskListKey,
        public TaskRecord $record,
        #[References('person')] public ?Reference $person,
        #[Derived] public \DateTimeInterface $since,
        #[References('person')] public ?Reference $assignee,
        public ?\DateTimeInterface $assignedAt,
        public array $notes,
        #[Derived] public ?TaskSecurityEvent $securityEvent,
        public ?PublicId $pluginId,
        #[Derived] public ?bool $staleBackup,
        #[Derived] public ?TaskTeachingOffer $teachingOffer,
        #[Derived] public ?TaskInstructorApplication $instructorApplication,
        #[Derived] public ?TaskRefundNotMade $refundNotMade,
        #[Derived] public ?TaskPersonEarning $personEarning,
        #[Derived] public ?TaskSessionListing $sessionListing,
        #[Derived] public ?TaskSourceRoll $sourceRoll,
        #[Derived] public ?TaskUnitToClear $unitToClear,
        #[Derived] public ?string $title,
        #[Derived] public ?int $count,
        #[Derived] public ?\DateTimeInterface $lastSeenAt,
        #[Derived] public ?TaskResolution $lastResolution,
        public ?string $fingerprint,
        #[Derived] public ?TaskFirstTerm $firstTerm,
        #[Derived] public ?TaskViolationReview $violationReview,
        #[Derived] public ?TaskReimbursementRequest $reimbursementRequest,
        #[Derived] public ?TaskAccountingPosting $accountingPosting,
    ) {}

    /**
     * The answer for a task.
     *
     * @param  TaskListKey  $taskListKey  Its task list.
     * @param  TaskState  $state  The task.
     * @param  \Closure(Person): bool  $mentionGiven  Whether the caller is given a mention of a person it is assigned to, who wrote a note or who resolved it.
     * @param  TaskDetailsShown  $detailsShown  Which facts that lead to where it is worked the caller may see.
     */
    public static function of(TaskListKey $taskListKey, TaskState $state, \Closure $mentionGiven, TaskDetailsShown $detailsShown): self
    {
        $fact = $state->detail;
        $person = $fact->person === null ? null : Reference::of($fact->person);
        $assignee = $state->assignee !== null && $mentionGiven($state->assignee) ? Reference::of($state->assignee) : null;
        $group = $fact->group;

        return new self(
            $fact->itemId(),
            $taskListKey,
            new TaskRecord($fact->type, $fact->recordId),
            $person,
            $fact->since,
            $assignee,
            $state->assignedAt,
            array_map(static fn (TaskNoteView $note): TaskNote => TaskNote::of($note, $mentionGiven), $state->notes),
            $fact->securityEvent === null ? null : TaskSecurityEvent::of($fact->securityEvent, $detailsShown->subjects),
            $detailsShown->plugins ? $fact->pluginId : null,
            $fact->type === TaskRecordType::LogEntry && $detailsShown->backups ? $fact->staleBackup : null,
            $taskListKey === TaskListKey::TeachingOffers && $fact->teachingOffer !== null ? TaskTeachingOffer::of($fact->teachingOffer) : null,
            $taskListKey === TaskListKey::InstructorApplications && $fact->instructorApplication !== null ? TaskInstructorApplication::of($fact->instructorApplication) : null,
            $taskListKey === TaskListKey::PaymentsWithNoMember && $fact->refundNotMade !== null ? TaskRefundNotMade::of($fact->refundNotMade) : null,
            $taskListKey === TaskListKey::InstructorPay && $fact->personEarning !== null ? TaskPersonEarning::of($fact->personEarning) : null,
            $taskListKey === TaskListKey::ListingsToPost && $fact->sessionListing !== null ? TaskSessionListing::of($fact->sessionListing) : null,
            $taskListKey === TaskListKey::SourceOutOfStep && $fact->sourceRoll !== null ? TaskSourceRoll::of($fact->sourceRoll) : null,
            $taskListKey === TaskListKey::ExpiredItems && $fact->unitToClear !== null ? TaskUnitToClear::of($fact->unitToClear) : null,
            $fact->title,
            $group?->count,
            $group?->lastSeenAt,
            $group?->lastResolution === null ? null : TaskResolution::of($group->lastResolution, $mentionGiven),
            $fact->logFingerprint,
            $taskListKey === TaskListKey::MembersWithoutAccessYet && $fact->firstTerm !== null ? TaskFirstTerm::of($fact->firstTerm) : null,
            $taskListKey === TaskListKey::ViolationsToReview && $fact->violationReview !== null ? TaskViolationReview::of($fact->violationReview) : null,
            $taskListKey === TaskListKey::Reimbursements && $fact->reimbursementRequest !== null ? TaskReimbursementRequest::of($fact->reimbursementRequest) : null,
            $taskListKey === TaskListKey::AccountingPostings && $fact->accountingPosting !== null ? TaskAccountingPosting::of($fact->accountingPosting) : null,
        );
    }
}
