<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\TaskLists;

use App\ApiClient\AccountingRecordType;
use App\ApiClient\PersonEarningStatus;
use App\ApiClient\ReimbursementRequestState;
use App\ApiClient\Task;
use App\ApiClient\TaskListKey;
use App\ApiClient\TaskRecordType;
use App\Http\Controllers\Admin\Accounting\AccountingPostingList;
use App\Http\Controllers\Admin\Sessions\ShowSession;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * Where a task leads (QUE-2, W-62): the screen on which the record its fact is about is seen and fixed,
 * offered only to a person who may make the call that screen reads by. The one map from a type of record to
 * its screen is here.
 *
 * A record leads to its own page where it has one, and otherwise to the list that holds it, at its row: a
 * line of the stored log to that line by its own id (LOG-4), or to Backups where the task is the backup
 * watch's report of a stale backup; a plugin's fault to that plugin's page where the task names it, and
 * otherwise to the plugins; a program with unmet demand or in need of a teacher to the Demand page filtered
 * to programs like it; a line of what an instructor earned to the Waiting tab of instructor pay while it
 * waits for approval, and to the Approved tab once approved; a reimbursement request to the Waiting tab, and
 * to the To pay tab once approved. A task of the task list out of step with the source leads to the
 * membership's page (MIG-42), a listing waiting to be posted by hand to its session's card Posted to
 * (EVT-38), a violation to review to the person's newest counting violation (VIO-5), and a posting to mend to
 * the posting log of the record it posts (PAY-15), each beside the person's own page.
 */
final readonly class RecordLinks
{
    /** What each type of record leads to: the route, the operation it is offered for, and what the link says. */
    private const array SCREENS = [
        'integrationKey' => ['admin.keys.show', 'readIntegrationKey', 'The key'],
        'webhookDelivery' => ['admin.webhookDeliveries.show', 'readWebhookDelivery', 'The delivery'],
        'logEntry' => ['admin.log', 'listLogEntries', 'The system log line'],
        'staleBackup' => ['admin.backups', 'readBackupStatus', 'The backups'],
        'jobQueueItem' => ['admin.jobs.queue', 'listJobQueueItems', 'Background jobs'],
        'scheduledJobRun' => ['admin.jobs.runs', 'listScheduledJobRuns', 'The failed runs'],
        'pluginFault' => ['admin.plugins', 'listPlugins', 'The plugins and their problems'],
        'pluginFaultAt' => ['admin.plugins.show', 'readPlugin', 'The plugin and its problems'],
        'securityEvent' => ['admin.taskLists.securityEvent', 'readSecurityEvent', 'The security event'],
        'payment' => ['admin.payments.show', 'readPayment', 'The payment'],
        'dispute' => ['admin.disputes.show', 'readDispute', 'The dispute'],
        'accountingPosting' => ['admin.accountingPostings.index', 'listAccountingPostings', 'The posting log'],
        'recoveryCase' => ['admin.recoveryCases.show', 'readRecoveryCase', 'The recovery case'],
        'programUnmetDemand' => ['admin.demand.index', 'listPrograms', 'Demand'],
        'programNeedsTeacher' => ['admin.demand.index', 'listPrograms', 'Demand'],
        'classNeedsTeacher' => ['admin.sessions.show', 'readSessionNeighbors', 'The class'],
        'teachingOffer' => ['admin.demand.offers', 'listTeachingOffers', 'The offer'],
        'registrationBlock' => ['admin.noShows.show', 'readRegistrationBlock', 'The block'],
        'noShowAppeal' => ['admin.noShows.appeal', 'readNoShowAppeal', 'The appeal'],
        'instructorApplication' => ['admin.demand.applications', 'listInstructorApplications', 'The application'],
        'personEarning' => ['admin.instructorPay.index', 'listAllPersonEarnings', 'The instructor\'s pay'],
        'personEarningApproved' => ['admin.instructorPay.approved', 'listPersonPaymentsDue', 'The instructor\'s pay'],
        'reimbursementRequest' => ['admin.reimbursements.index', 'listReimbursementRequests', 'The reimbursement request'],
        'reimbursementRequestOwed' => ['admin.reimbursements.toPay', 'listPersonPaymentsDue', 'The reimbursement to pay'],
        'sourceRoll' => ['admin.memberships.show', 'readMembership', 'The membership'],
        'sessionListing' => ['admin.sessions.show', 'readSessionNeighbors', 'The session'],
        'feedbackReport' => ['admin.feedback.show', 'readFeedbackReport', 'The report'],
        'violation' => ['admin.violations.show', 'readViolation', 'The violation'],
    ];

    /**
     * The types of record that lead to their own screen even where the task is about a person, since each is
     * worked there and not on the person's page (W-16, W-123, PAY-26, EVT-18, EVT-41, EVT-21, EVT-22, INS-5,
     * PAY-76, PAY-78, ADM-19, VIO-5, PAY-15).
     */
    public const array OWN_PAGE = ['payment', 'dispute', 'accountingPosting', 'recoveryCase', 'teachingOffer', 'instructorApplication', 'registrationBlock', 'noShowAppeal', 'personEarning', 'reimbursementRequest', 'feedbackReport', 'violation'];

    /**
     * Whether a task about a person leads on to another screen as well as to the person's page: one of a
     * record of {@see OWN_PAGE}, or of the task list out of step with the source, whose membership is worked on
     * its own page.
     *
     * @param  Task  $item  The task.
     */
    public static function leadsOn(Task $item): bool
    {
        $type = $item->record->type instanceof TaskRecordType ? $item->record->type->value : $item->record->type;

        return $item->sourceRoll !== null || in_array($type, self::OWN_PAGE, true);
    }

    /**
     * @param  UrlGenerator  $urls  The screens' addresses.
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(
        private UrlGenerator $urls,
        private CurrentPerson $access,
    ) {}

    /**
     * Where a task about anything but a person, about a record of {@see OWN_PAGE}, or of the task list out of
     * step with the source ({@see leadsOn()}), leads.
     *
     * @param  Task  $item  The task.
     * @return ?array{label: string, address: string} Null where the person may not open that screen, or
     *                                                the type is one this frontend does not know.
     */
    public function for(Task $item): ?array
    {
        $type = $item->record->type instanceof TaskRecordType ? $item->record->type->value : $item->record->type;
        $taskList = $item->taskListKey instanceof TaskListKey ? $item->taskListKey->value : $item->taskListKey;
        $screen = match (true) {
            $item->sourceRoll !== null => 'sourceRoll',
            $type === 'logEntry' && $item->staleBackup === true => 'staleBackup',
            $type === 'pluginFault' && $item->pluginId !== null => 'pluginFaultAt',
            $type === 'program' && $taskList === TaskListKey::Demand->value => 'programUnmetDemand',
            $type === 'program' && $taskList === TaskListKey::NeedsTeacher->value => 'programNeedsTeacher',
            $type === 'event' && $taskList === TaskListKey::NeedsTeacher->value => 'classNeedsTeacher',
            $type === 'personEarning' && $item->personEarning?->status === PersonEarningStatus::Approved => 'personEarningApproved',
            $type === 'reimbursementRequest' && $item->reimbursementRequest?->state === ReimbursementRequestState::Approved => 'reimbursementRequestOwed',
            default => $type,
        };
        $to = self::SCREENS[$screen] ?? null;
        if ($to === null || ! $this->access->mayCall($to[1])) {
            return null;
        }
        $id = $item->record->id;
        $parameters = match ($screen) {
            'integrationKey' => ['integrationKeyId' => $id],
            'webhookDelivery' => ['webhookDeliveryId' => $id],
            'logEntry' => ['id' => $id],
            'scheduledJobRun' => ['state' => 'failed'],
            'pluginFaultAt' => ['pluginId' => (string) $item->pluginId],
            'securityEvent' => ['securityEventId' => $id],
            'payment' => ['paymentId' => $id],
            'dispute' => ['disputeId' => $id],
            'recoveryCase' => ['recoveryCaseId' => $id],
            'programUnmetDemand' => ['unmetDemand' => 'yes'],
            'programNeedsTeacher' => ['needsTeacher' => 'yes'],
            'classNeedsTeacher' => ['sessionId' => $id],
            'registrationBlock' => ['registrationBlockId' => $id],
            'noShowAppeal' => ['noShowAppealId' => $id],
            'sourceRoll' => ['membershipId' => (string) $item->sourceRoll?->membershipId],
            'sessionListing' => ['sessionId' => $item->sessionListing === null ? $id : $item->sessionListing->session->id],
            'feedbackReport' => ['feedbackReportId' => $id],
            'violation' => ['violationId' => $id],
            'accountingPosting' => $item->accountingPosting === null ? [] : [
                AccountingPostingList::TYPE => $item->accountingPosting->recordType instanceof AccountingRecordType ? $item->accountingPosting->recordType->value : $item->accountingPosting->recordType,
                AccountingPostingList::RECORD => $item->accountingPosting->recordId,
            ],
            default => [],
        };
        $url = $this->urls->route($to[0], $parameters);

        $anchor = match ($screen) {
            'teachingOffer' => '#offer-'.$id,
            'instructorApplication' => '#application-'.$id,
            'personEarning', 'personEarningApproved' => '#earning-'.$id,
            'reimbursementRequest' => '#reimbursementRequest-'.$id,
            'sessionListing' => '#'.ShowSession::LISTINGS,
            default => '',
        };

        return ['label' => $to[2], 'address' => $url.$anchor];
    }
}
