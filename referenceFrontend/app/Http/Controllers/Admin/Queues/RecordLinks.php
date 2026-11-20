<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Queues;

use App\ApiClient\InstructorEarningStatus;
use App\ApiClient\PermissionKey;
use App\ApiClient\QueueItem;
use App\ApiClient\QueueKey;
use App\ApiClient\QueueRecordType;
use App\Http\Controllers\Admin\Events\ShowEvent;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * Where a queue item leads (docs/design.md QUE-2, W-62 step 2): the screen on which the record its fact
 * is about is seen and fixed, offered only to a person who holds the permission that screen's operation
 * asks for. A person leads to their page; a key to the key's page; a webhook delivery to its page; a
 * line of the stored log to that line by its own id (R107), or to Backups where the item says it is the
 * backup watch's report of a stale backup; an item of the job queue to the job queue, since it is a job
 * that failed or one a worker holds too long; a failed run of a scheduled job to the failed runs; a
 * plugin's fault to that plugin's page, where the item names it, and otherwise to the plugins;
 * an item of the security events to its own page, which reads it by its id; a payment waiting for a
 * decision and a dispute each to its own page, even where the item is about a person ({@see OWN_PAGE}).
 * A course that is not meeting demand, or that needs a teacher, leads to the Demand tab of Class demand
 * filtered to courses like it; a class that needs a teacher to its page; an offer to teach to its row of
 * the Offers tab; an instructor application to its row of the Applications tab; a block from registering
 * to its page, and an appeal of a no-show to its page; a line of what an instructor earned to its row of
 * the Waiting tab of instructor pay while it waits for approval, and of the Approved tab once approved;
 * a paid line to the Paid tab, filtered to its instructor where the item names them; and a line whose
 * instructor's question waits for an answer to its row of the Questions tab, whatever its status.
 * An item of the queue out of step with the source, about the person a membership billed here covers,
 * leads to that membership's page (MIG-42), beside the person's own page its heading leads to. A listing
 * of an event waiting to be posted by hand leads to its event's page, at its card "Posted to" (EVT-38).
 * The one map from a type of record to its screen is here.
 */
final readonly class RecordLinks
{
    /** What each type of record leads to: the route, the permission it is offered for, and what the link says. */
    private const array SCREENS = [
        'integrationKey' => ['admin.keys.show', PermissionKey::SystemIntegrationKeyView, 'The key'],
        'webhookDelivery' => ['admin.webhookDeliveries.show', PermissionKey::SystemWebhookDeliveryView, 'The delivery'],
        'logEntry' => ['admin.log', PermissionKey::SystemLogView, 'The system log line'],
        'staleBackup' => ['admin.backups', PermissionKey::SystemBackupView, 'The backups'],
        'jobQueueItem' => ['admin.jobs.queue', PermissionKey::SystemJobView, 'Background tasks'],
        'scheduledJobRun' => ['admin.jobs.runs', PermissionKey::SystemJobView, 'The failed runs'],
        'pluginFault' => ['admin.plugins', PermissionKey::SystemPluginView, 'The plugins and their problems'],
        'pluginFaultAt' => ['admin.plugins.show', PermissionKey::SystemPluginView, 'The plugin and its problems'],
        'securityEvent' => ['admin.queues.securityEvent', PermissionKey::SystemRateLimitView, 'The security event'],
        'payment' => ['admin.payments.show', PermissionKey::MoneyPaymentView, 'The payment'],
        'dispute' => ['admin.disputes.show', PermissionKey::MoneyDisputeView, 'The dispute'],
        'recoveryCase' => ['admin.recoveryCases.show', PermissionKey::MoneyRecoveryView, 'The recovery case'],
        'courseNotMeetingDemand' => ['admin.classDemand.index', PermissionKey::EventsDemandView, 'Class demand'],
        'courseNeedsTeacher' => ['admin.classDemand.index', PermissionKey::EventsDemandView, 'Class demand'],
        'classNeedsTeacher' => ['admin.events.show', PermissionKey::EventsEventViewAll, 'The class'],
        'teachingOffer' => ['admin.classDemand.offers', PermissionKey::EventsTeachingOfferView, 'The offer'],
        'registrationBlock' => ['admin.noShows.show', PermissionKey::EventsRegistrationBlockView, 'The block'],
        'noShowAppeal' => ['admin.noShows.appeal', PermissionKey::EventsRegistrationBlockView, 'The appeal'],
        'instructorApplication' => ['admin.classDemand.applications', PermissionKey::EventsInstructorApplicationView, 'The application'],
        'instructorEarning' => ['admin.instructorPay.index', PermissionKey::MoneyInstructorPayView, 'The instructor\'s pay'],
        'instructorEarningApproved' => ['admin.instructorPay.approved', PermissionKey::MoneyInstructorPayView, 'The instructor\'s pay'],
        'instructorEarningPaid' => ['admin.instructorPay.paid', PermissionKey::MoneyInstructorPayView, 'The instructor\'s payments'],
        'instructorEarningQuestioned' => ['admin.instructorPay.questions', PermissionKey::MoneyInstructorPayView, 'The question'],
        'sourceRoll' => ['admin.memberships.show', PermissionKey::MembersMembershipView, 'The membership'],
        'eventListing' => ['admin.events.show', PermissionKey::EventsEventViewAll, 'The event'],
    ];

    /**
     * The types of record that lead to their own page even where the item is about a person: a payment
     * waiting for the treasurer's decision, a dispute and a case of a failed payment are worked on their
     * own pages (W-16, W-123, PAY-26), and an offer to teach, which is about its instructor, is answered
     * on the Offers tab of Class demand (EVT-18), as an instructor application, about the person who
     * applied, is on the Applications tab (EVT-41), and a block from registering and an appeal of a
     * no-show, each about its person, are decided on their own pages (EVT-21, EVT-22), and a line of what
     * an instructor earned, about its instructor, is reviewed on the treasurer's page of instructor pay
     * (INS-5).
     */
    public const array OWN_PAGE = ['payment', 'dispute', 'recoveryCase', 'teachingOffer', 'instructorApplication', 'registrationBlock', 'noShowAppeal', 'instructorEarning'];

    /**
     * Whether an item about a person leads on to another screen as well as to the person's page: one of a
     * record of {@see OWN_PAGE}, or of the queue out of step with the source, whose membership is worked on
     * its own page.
     *
     * @param  QueueItem  $item  The item.
     */
    public static function leadsOn(QueueItem $item): bool
    {
        $type = $item->record->type instanceof QueueRecordType ? $item->record->type->value : $item->record->type;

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
     * Where an item about anything but a person, about a record of {@see OWN_PAGE}, or of the queue out of
     * step with the source ({@see leadsOn()}), leads.
     *
     * @param  QueueItem  $item  The item.
     * @return ?array{label: string, address: string} Null where the person may not open that screen, or
     *                                                the type is one this frontend does not know.
     */
    public function for(QueueItem $item): ?array
    {
        $type = $item->record->type instanceof QueueRecordType ? $item->record->type->value : $item->record->type;
        $queue = $item->queueKey instanceof QueueKey ? $item->queueKey->value : $item->queueKey;
        $screen = match (true) {
            $item->sourceRoll !== null => 'sourceRoll',
            $type === 'logEntry' && $item->staleBackup === true => 'staleBackup',
            $type === 'pluginFault' && $item->pluginId !== null => 'pluginFaultAt',
            $type === 'course' && $queue === QueueKey::ClassDemand->value => 'courseNotMeetingDemand',
            $type === 'course' && $queue === QueueKey::NeedsTeacher->value => 'courseNeedsTeacher',
            $type === 'event' && $queue === QueueKey::NeedsTeacher->value => 'classNeedsTeacher',
            $type === 'instructorEarning' && $item->instructorEarning?->questioned === true => 'instructorEarningQuestioned',
            $type === 'instructorEarning' && $item->instructorEarning?->status === InstructorEarningStatus::Approved => 'instructorEarningApproved',
            $type === 'instructorEarning' && $item->instructorEarning?->status === InstructorEarningStatus::Paid => 'instructorEarningPaid',
            default => $type,
        };
        $to = self::SCREENS[$screen] ?? null;
        if ($to === null || ! $this->access->holds($to[1])) {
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
            'instructorEarningPaid' => $item->person === null ? [] : ['personId' => $item->person->id],
            'sourceRoll' => ['membershipId' => (string) $item->sourceRoll?->membershipId],
            'eventListing' => ['eventId' => $item->eventListing === null ? $id : $item->eventListing->eventId],
            default => [],
        };
        $address = $this->urls->route($to[0], $parameters);

        $anchor = match ($screen) {
            'teachingOffer' => '#offer-'.$id,
            'instructorApplication' => '#application-'.$id,
            'instructorEarning', 'instructorEarningApproved', 'instructorEarningQuestioned' => '#earning-'.$id,
            'eventListing' => '#'.ShowEvent::LISTINGS,
            default => '',
        };

        return ['label' => $to[2], 'address' => $address.$anchor];
    }
}
