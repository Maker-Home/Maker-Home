<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\TaskLists;

use App\ApiClient\InstructorEarningStatus;
use App\ApiClient\ReimbursementRequestState;
use App\ApiClient\Task;
use App\ApiClient\TaskListKey;
use App\ApiClient\TaskRecordType;
use App\Http\Controllers\Admin\Events\ShowEvent;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * Where a task leads (docs/design.md QUE-2, W-62 step 2): the screen on which the record its fact
 * is about is seen and fixed, offered only to a person who may make the call that screen reads by. A
 * person leads to their page; a key to the key's page; a webhook delivery to its page; a line of the
 * stored log to that line by its own id (R107), or to Backups where the task says it is the
 * backup watch's report of a stale backup; an item of the job queue to the job queue, since it is a job
 * that failed or one a worker holds too long; a failed run of a scheduled job to the failed runs; a
 * plugin's fault to that plugin's page, where the task names it, and otherwise to the plugins;
 * a task of the security events to its own page, which reads it by its id; a payment waiting for a
 * decision and a dispute each to its own page, even where the task is about a person ({@see OWN_PAGE}).
 * A course that is not meeting demand, or that needs a teacher, leads to the Demand tab of Class demand
 * filtered to courses like it; a class that needs a teacher to its page; an offer to teach to its row of
 * the Offers tab; an instructor application to its row of the Applications tab; a block from registering
 * to its page, and an appeal of a no-show to its page; a line of what an instructor earned to its row of
 * the Waiting tab of instructor pay while it waits for approval, and of the Approved tab once approved.
 * A task of the task list out of step with the source, about the person a membership billed here covers,
 * leads to that membership's page (MIG-42), beside the person's own page its heading leads to. A listing
 * of an event waiting to be posted by hand leads to its event's page, at its card "Posted to" (EVT-38). A
 * feedback report leads to its own page (ADM-19). A task of Violations to review leads to the person's newest
 * counting violation's page, beside the person's own page (VIO-5).
 * The one map from a type of record to its screen is here.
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
        'recoveryCase' => ['admin.recoveryCases.show', 'readRecoveryCase', 'The recovery case'],
        'courseNotMeetingDemand' => ['admin.classDemand.index', 'listCourses', 'Class demand'],
        'courseNeedsTeacher' => ['admin.classDemand.index', 'listCourses', 'Class demand'],
        'classNeedsTeacher' => ['admin.events.show', 'readEventNeighbors', 'The class'],
        'teachingOffer' => ['admin.classDemand.offers', 'listTeachingOffers', 'The offer'],
        'registrationBlock' => ['admin.noShows.show', 'readRegistrationBlock', 'The block'],
        'noShowAppeal' => ['admin.noShows.appeal', 'readNoShowAppeal', 'The appeal'],
        'instructorApplication' => ['admin.classDemand.applications', 'listInstructorApplications', 'The application'],
        'instructorEarning' => ['admin.instructorPay.index', 'listInstructorEarnings', 'The instructor\'s pay'],
        'instructorEarningApproved' => ['admin.instructorPay.approved', 'listInstructorPaymentsDue', 'The instructor\'s pay'],
        'reimbursementRequest' => ['admin.reimbursements.index', 'listReimbursementRequests', 'The reimbursement request'],
        'reimbursementRequestOwed' => ['admin.reimbursements.toPay', 'listInstructorPaymentsDue', 'The reimbursement to pay'],
        'sourceRoll' => ['admin.memberships.show', 'readMembership', 'The membership'],
        'eventListing' => ['admin.events.show', 'readEventNeighbors', 'The event'],
        'feedbackReport' => ['admin.feedback.show', 'readFeedbackReport', 'The report'],
        'violation' => ['admin.violations.show', 'readViolation', 'The violation'],
    ];

    /**
     * The types of record that lead to their own page even where the task is about a person: a payment
     * waiting for the treasurer's decision, a dispute and a case of a failed payment are worked on their
     * own pages (W-16, W-123, PAY-26), and an offer to teach, which is about its instructor, is answered
     * on the Offers tab of Class demand (EVT-18), as an instructor application, about the person who
     * applied, is on the Applications tab (EVT-41), and a block from registering and an appeal of a
     * no-show, each about its person, are decided on their own pages (EVT-21, EVT-22), and a line of what
     * an instructor earned, about its instructor, is reviewed on the treasurer's page of instructor pay
     * (INS-5), as a reimbursement request, about its person, is answered on the Waiting tab of the page
     * Reimbursements, and paid, where it is paid out, from its To pay tab (PAY-76, PAY-78),
     * and a feedback report, about the person who sent it, is read and closed on its own page (ADM-19),
     * and a person's newest counting violation, about the person, is reviewed on its own page (VIO-5).
     */
    public const array OWN_PAGE = ['payment', 'dispute', 'recoveryCase', 'teachingOffer', 'instructorApplication', 'registrationBlock', 'noShowAppeal', 'instructorEarning', 'reimbursementRequest', 'feedbackReport', 'violation'];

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
            $type === 'course' && $taskList === TaskListKey::ClassDemand->value => 'courseNotMeetingDemand',
            $type === 'course' && $taskList === TaskListKey::NeedsTeacher->value => 'courseNeedsTeacher',
            $type === 'event' && $taskList === TaskListKey::NeedsTeacher->value => 'classNeedsTeacher',
            $type === 'instructorEarning' && $item->instructorEarning?->status === InstructorEarningStatus::Approved => 'instructorEarningApproved',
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
            'courseNotMeetingDemand' => ['notMeetingDemand' => 'yes'],
            'courseNeedsTeacher' => ['needsTeacher' => 'yes'],
            'classNeedsTeacher' => ['eventId' => $id],
            'registrationBlock' => ['registrationBlockId' => $id],
            'noShowAppeal' => ['noShowAppealId' => $id],
            'sourceRoll' => ['membershipId' => (string) $item->sourceRoll?->membershipId],
            'eventListing' => ['eventId' => $item->eventListing === null ? $id : $item->eventListing->event->id],
            'feedbackReport' => ['feedbackReportId' => $id],
            'violation' => ['violationId' => $id],
            default => [],
        };
        $address = $this->urls->route($to[0], $parameters);

        $anchor = match ($screen) {
            'teachingOffer' => '#offer-'.$id,
            'instructorApplication' => '#application-'.$id,
            'instructorEarning', 'instructorEarningApproved' => '#earning-'.$id,
            'reimbursementRequest' => '#reimbursementRequest-'.$id,
            'eventListing' => '#'.ShowEvent::LISTINGS,
            default => '',
        };

        return ['label' => $to[2], 'address' => $address.$anchor];
    }
}
