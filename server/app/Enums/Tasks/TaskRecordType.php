<?php

declare(strict_types=1);

namespace App\Enums\Tasks;

/**
 * What type of record a task's fact is about: the record
 * a person opens to work the task. A note or a take on a task is kept by the task list, this type and the
 * record's id.
 */
enum TaskRecordType: string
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

    /** One fault of a plugin. */
    case PluginFault = 'pluginFault';

    /** One error line of the stored log (LOG-4, LOG-5). */
    case LogEntry = 'logEntry';

    /** One fold of the security events that reached its type's number (SEC-28), read by its id at `/securityEvents/{id}`. */
    case SecurityEvent = 'securityEvent';

    // The recovery part.

    /** A case of a failed payment (PAY-22). */
    case RecoveryCase = 'recoveryCase';

    // The memberships part.

    /** A membership. */
    case Membership = 'membership';

    // The services part.

    /** A holding of an extra service (SVC-12). */
    case RecurringItem = 'recurringItem';

    // The payment reports part.

    /** A dispute of a payment (PAY-11). */
    case Dispute = 'dispute';

    // The legacy subscriptions part.

    /** A payment that arrived for no member on record (PAY-54). */
    case HeldPayment = 'heldPayment';

    // The ledger part.

    /** A payment kept as credit awaiting a decision, read at `/payments/{id}` (PAY-41). */
    case Payment = 'payment';

    // The registrations part.

    /** A registration for an event, read at `/eventRegistrations/{id}` (CERT-5). */
    case Registration = 'registration';

    /** An event, read at `/events/{id}`, whose attendance is due (EVT-24). */
    case Event = 'event';

    // The class change requests part.

    /** A request to move or cancel a class, read at `/eventChangeRequests` (EVT-11). */
    case EventChangeRequest = 'eventChangeRequest';

    // The no-shows part.

    /** A block from registering for missed classes, read at `/registrationBlocks/{id}` (EVT-21). */
    case RegistrationBlock = 'registrationBlock';

    /** An appeal of a no-show, read at `/noShowAppeals/{id}` (EVT-22). */
    case NoShowAppeal = 'noShowAppeal';

    // The class demand part.

    /** A course, read at `/courses/{id}`, that needs a teacher or is not meeting demand (EVT-20, REP-10). */
    case Course = 'course';

    // The teaching offers part.

    /** An offer to teach, read at `/teachingOffers` and answered there (EVT-18). */
    case TeachingOffer = 'teachingOffer';

    // The instructor applications part.

    /** An instructor application, read at `/instructorApplications` and answered there (EVT-41). */
    case InstructorApplication = 'instructorApplication';

    // The instructor pay part.

    /** A line of what an instructor earned for a class, read in `/instructorEarnings` (INS-5). */
    case InstructorEarning = 'instructorEarning';

    /** A reimbursement request that waits, or is approved paid out and owed, read at `/reimbursementRequests/{reimbursementRequestId}` (PAY-76). */
    case ReimbursementRequest = 'reimbursementRequest';

    // The event listings part.

    /** A listing of an event at a place it is posted to, marked posted at `/events/{eventId}/listings/{publisherId}/markPosted` (EVT-38). */
    case EventListing = 'eventListing';

    // The feedback part.

    /** A feedback report, read at `/feedbackReports/{feedbackReportId}` (ADM-19). */
    case FeedbackReport = 'feedbackReport';

    // The violations part.

    /** A person's newest counting violation, read at `/violations/{violationId}`, while their points are at or over a threshold (VIO-5). */
    case Violation = 'violation';
}
