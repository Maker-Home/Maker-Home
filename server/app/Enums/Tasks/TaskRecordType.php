<?php

declare(strict_types=1);

namespace App\Enums\Tasks;

/**
 * What type of record a task's fact is about: the record a person opens to work the task.
 *
 * A note or a take on a task is kept by the task list, this type and the record's id.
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

    // The accounting export part.

    /** A posting of a record to the books, listed at `/accountingPostings` and retried or posted again there (PAY-15). */
    case AccountingPosting = 'accountingPosting';

    // The legacy subscriptions part.

    /** A payment that arrived for no member on record (PAY-54). */
    case HeldPayment = 'heldPayment';

    // The ledger part.

    /** A payment kept as credit awaiting a decision, read at `/payments/{id}` (PAY-41). */
    case Payment = 'payment';

    // The registrations part.

    /** A registration for a session, read at `/registrations/{id}` (CERT-5). */
    case Registration = 'registration';

    /** A session, read at `/sessions/{id}`, whose attendance is due (EVT-24). */
    case Event = 'event';

    // The session change requests part.

    /** A request to move or cancel a session, read at `/sessionChangeRequests` (EVT-11). */
    case SessionChangeRequest = 'sessionChangeRequest';

    // The no-shows part.

    /** A block from registering for missed sessions, read at `/registrationBlocks/{id}` (EVT-21). */
    case RegistrationBlock = 'registrationBlock';

    /** An appeal of a no-show, read at `/noShowAppeals/{id}` (EVT-22). */
    case NoShowAppeal = 'noShowAppeal';

    // The session demand part.

    /** A program, read at `/programs/{id}`, that needs a teacher or has unmet demand (EVT-20, REP-10). */
    case Program = 'program';

    // The teaching offers part.

    /** An offer to teach, read at `/teachingOffers` and answered there (EVT-18). */
    case TeachingOffer = 'teachingOffer';

    // The instructor applications part.

    /** An instructor application, read at `/instructorApplications` and answered there (EVT-41). */
    case InstructorApplication = 'instructorApplication';

    // The instructor pay part.

    /** A line of what an instructor earned for a session, read in `/personEarnings` (INS-5). */
    case PersonEarning = 'personEarning';

    /** A reimbursement request that waits, or is approved paid out and owed, read at `/reimbursementRequests/{reimbursementRequestId}` (PAY-76). */
    case ReimbursementRequest = 'reimbursementRequest';

    // The session listings part.

    /** A listing of a session at a place it is posted to, marked posted at `/sessions/{sessionId}/listings/{publisherId}/markPosted` (EVT-38). */
    case SessionListing = 'sessionListing';

    // The feedback part.

    /** A feedback report, read at `/feedbackReports/{feedbackReportId}` (ADM-19). */
    case FeedbackReport = 'feedbackReport';

    // The violations part.

    /** A person's newest counting violation, read at `/violations/{violationId}`, while their points are at or over a threshold (VIO-5). */
    case Violation = 'violation';
}
