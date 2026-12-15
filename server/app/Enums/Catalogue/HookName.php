<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

/**
 * The names of hooks as the API carries them (docs/design.md section 6.3, API-10): the catalogue
 * `x-catalogues.hooks`. A hook is announced by its name and never by a string.
 */
enum HookName: string
{
    /** A person's record was made. It carries the id and the names of the fields it was made with (R152). */
    case PersonCreated = 'person.created';

    /** A person's record changed. It carries the id and the names of the fields that changed (R152). */
    case PersonUpdated = 'person.updated';

    /** Two records of one person were merged into one. It carries the id kept and the id merged (MEM-14, R152). */
    case PersonMerged = 'person.merged';

    /**
     * A membership began (MEM-4, MEM-5). It means the membership began, not that the person is in good
     * standing: an agreement still to be signed can hold them at pending, and standing is derived, with no
     * hook of its own. A listener that needs good standing asks standing.
     */
    case MembershipStarted = 'membership.started';

    /**
     * A person joined (MEM-4, MEM-24): a membership's first payment went through, or a membership began for them,
     * whether or not its first term has started. It is announced with every `membership.started` that has not
     * had it already, and alone at the payment of a first term that waits for a program, so the welcome and the
     * invitation to chat go at joining, once.
     */
    case MembershipJoined = 'membership.joined';

    /** A membership was paid for another term. */
    case MembershipRenewed = 'membership.renewed';

    /**
     * The first term of a membership whose plan names a program started: its holder completed the program, or
     * the limit on the first term's start ran out (MEM-24). It carries the membership's id, the holder's, the
     * term's first day, the day it is paid through and what started it, `programCompleted` or `limitReached`.
     */
    case MembershipFirstTermStarted = 'membership.firstTermStarted';

    /** A membership moved to another plan (MEM-7). */
    case MembershipPlanChanged = 'membership.planChanged';

    /** A membership that was not paid went into its grace period (MEM-6). */
    case MembershipGraceStarted = 'membership.graceStarted';

    /** The grace period of a membership that was not paid ended (MEM-6). */
    case MembershipLapsed = 'membership.lapsed';

    /** A membership was canceled, while its paid time still runs (MEM-9). */
    case MembershipCanceled = 'membership.canceled';

    /** A membership reached its end: an assigned one its end date, or a canceled one its last paid day (MEM-9, MEM-11). */
    case MembershipEnded = 'membership.ended';

    /** A member was suspended (MEM-10). */
    case MembershipSuspended = 'membership.suspended';

    /** A suspension was lifted (MEM-10). */
    case MembershipReinstated = 'membership.reinstated';

    /** An integration key that should call regularly has not (INT-14). */
    case IntegrationQuiet = 'integration.quiet';

    /** An integration key that had gone quiet called again (INT-14). */
    case IntegrationHeard = 'integration.heard';

    /** A plugin was first recorded, or its state or its settings changed (INT-6, INT-15). */
    case PluginChanged = 'plugin.changed';

    /** A message to an address failed (MSG-6). */
    case MessageBounced = 'message.bounced';

    /** A recipient marked a message as unwanted (MSG-6). */
    case MessageComplained = 'message.complained';

    /** A person signed in from a device not seen before (MSG-2, NTF-9). */
    case SignInNewDevice = 'signIn.newDevice';

    /** A person's password changed (MSG-2, NTF-9). */
    case PasswordChanged = 'password.changed';

    /** A person's sign-in address changed. It carries the ids of the change (MEM-21, R152). */
    case SignInAddressChanged = 'signInAddress.changed';

    /** A person set up a second factor (MSG-2, NTF-9). */
    case SecondFactorSetUp = 'secondFactor.setUp';

    /** A person removed a second factor (MSG-2, NTF-9). */
    case SecondFactorRemoved = 'secondFactor.removed';

    /** A person's second factor was reset (MSG-2, NTF-9). */
    case SecondFactorReset = 'secondFactor.reset';

    /** An admin set a temporary password for a person (SEC-69, NTF-9). */
    case TemporaryPasswordSet = 'temporaryPassword.set';

    /** A person was given a role (PRM-7). */
    case RoleGranted = 'role.granted';

    /** A person's holding of a role ended (PRM-6, PRM-7). */
    case RoleEnded = 'role.ended';

    /**
     * A holding with no limit of a role that carries the global admin permission keeps working though a
     * certification the role needs does not count for its holder (PRM-7): announced at once when the
     * certification is revoked, and once a day until it counts again. It carries the person's id, the
     * role's and the certification's.
     */
    case RoleNeededCertificationStopped = 'role.neededCertificationStopped';

    /** An integration key was made (SEC-28). */
    case IntegrationKeyCreated = 'integrationKey.created';

    /** An integration key was revoked (SEC-28). */
    case IntegrationKeyRevoked = 'integrationKey.revoked';

    /** An integration key was replaced by a new one (SEC-28, R72). */
    case IntegrationKeyReplaced = 'integrationKey.replaced';

    /** A phone was enrolled for a person's badge. It carries the person's id, the enrollment's, and `replacedBadgeEnrollmentId`, the id of the person's enrollment under the same device id that it replaced, or null where it replaced none (ACC-26, NTF-9). */
    case BadgeEnrollmentCreated = 'badgeEnrollment.created';

    /** An access card was assigned to a person. It carries the person's id and the card's, and never its number (ACC-18, NTF-9). */
    case AccessCardAssigned = 'accessCard.assigned';

    /** An access card stopped being a person's: unassigned by itself, or replaced. It carries the person's id and the card's, and never its number (ACC-6, ACC-18, NTF-9). */
    case AccessCardUnassigned = 'accessCard.unassigned';

    /** A personal token was revoked through the API. It carries the person's id, the token's, whether someone other than the person revoked it, and whether an integration key alone did (API-18). */
    case PersonalTokenRevoked = 'personalToken.revoked';

    /** An outgoing webhook subscription was added, changed or removed (INT-8, R143, R219). */
    case WebhookSubscriptionChanged = 'webhookSubscription.changed';

    // The agreements part.

    /**
     * A person signed a version of an agreement, for themselves or a child (AGR-2). Where the signature
     * lifts a hold on the person's standing, this is the hook announced (MEM-6).
     */
    case AgreementSigned = 'agreement.signed';

    /**
     * A new version of an agreement was published (AGR-1). It carries the agreement's key, the version's
     * number and, where it requires everyone to sign again, the day by which they must; null where it does
     * not (AGR-3).
     */
    case AgreementVersionPublished = 'agreement.versionPublished';

    /**
     * A person who signed an earlier version of an agreement is asked to sign the current one by a day,
     * announced when it is published and 7 days before the day (AGR-3). It carries the person's id, the
     * agreement's key, the number of the version that asks it and the day.
     */
    case AgreementSignAgainDue = 'agreement.signAgainDue';

    /**
     * A person's signature of an agreement runs out within the days the organization tells them ahead,
     * announced once for the day it runs out (AGR-10). It carries the person's id, the agreement's key,
     * the number of the version current then and the first day they are no longer current.
     */
    case AgreementSignatureExpiring = 'agreement.signatureExpiring';

    // The services part.

    /** A person began to hold an extra service (SVC-2). */
    case RecurringItemStarted = 'recurringItem.started';

    /** A holding of an extra service was paid for another term (SVC-3). */
    case RecurringItemRenewed = 'recurringItem.renewed';

    /** A holding of an extra service will expire soon (SVC-6). */
    case RecurringItemExpiring = 'recurringItem.expiring';

    /** A holding of an extra service expired (SVC-4). */
    case RecurringItemExpired = 'recurringItem.expired';

    /** A holding of an extra service ended and its unit is free (SVC-8). */
    case RecurringItemEnded = 'recurringItem.ended';

    /** A unit of an extra service was offered to a person on its waitlist, held for them for a while (SVC-10). */
    case ItemWaitlistOffered = 'item.waitlistOffered';

    // The payments part.

    /** A payment was taken (PAY-5). */
    case PaymentSucceeded = 'payment.succeeded';

    /** A charge failed, with its reason (PAY-21). */
    case PaymentFailed = 'payment.failed';

    /** Money of a payment went back to its payer (PAY-10). */
    case PaymentRefunded = 'payment.refunded';

    /** A payer disputed a payment with their bank (PAY-11). */
    case PaymentDisputed = 'payment.disputed';

    /** A saved method will run out before its next renewal (PAY-20). */
    case PaymentMethodExpiring = 'paymentMethod.expiring';

    // The recovery part.

    /** A case of a failed payment was opened (PAY-22). */
    case RecoveryCaseOpened = 'recoveryCase.opened';

    /** A case of a failed payment reached the day a person should get in touch (PAY-23). */
    case RecoveryCaseNeedsContact = 'recoveryCase.needsContact';

    /** A case of a failed payment was recovered or closed (PAY-22). */
    case RecoveryCaseClosed = 'recoveryCase.closed';

    // The mailing lists part.

    /** An address was subscribed to a mailing list (MSG-5). */
    case MailingListSubscribed = 'mailingList.subscribed';

    /** An address was unsubscribed from a mailing list (MSG-5). */
    case MailingListUnsubscribed = 'mailingList.unsubscribed';

    // The sessions part.

    /** A session was published, so it is on the calendar. It carries the session's id (EVT-2, EVT-8). */
    case SessionPublished = 'session.published';

    /**
     * A published session changed: its start, its end, its areas, its place, its words, its prices or its picture. It carries the session's
     * id and the names of the fields that changed (EVT-8).
     */
    case SessionChanged = 'session.changed';

    /**
     * A published session was canceled. It stays on the calendar, marked canceled with its reason, until it
     * is over. It carries the session's id (EVT-8).
     */
    case SessionCanceled = 'session.canceled';

    /**
     * A session's attendance came due and was not submitted: the organization's number of days passed since
     * it ended, and it had a confirmed registration. Announced once for a session. It carries
     * the session's id (EVT-24).
     */
    case SessionAttendanceDue = 'session.attendanceDue';

    /**
     * A session's attendance was submitted (EVT-10, EVT-24): announced in the transaction that submits it,
     * once for a session, since a submission is final. It carries the session's id; a listener reads who was
     * checked in from the session (EVT-47).
     */
    case SessionAttendanceSubmitted = 'session.attendanceSubmitted';

    // The registrations part.

    /**
     * A registration for a session was confirmed: at once for one with nothing to pay, or once its payment
     * was recorded. It carries the registration's, the session's and the person's ids (EVT-3).
     */
    case RegistrationConfirmed = 'registration.confirmed';

    /**
     * A registration for a session was canceled, by its person, by an admin, or because its payment did not
     * go through, and its seat is free. It carries the registration's, the session's and the person's ids (EVT-7).
     */
    case RegistrationCanceled = 'registration.canceled';

    /**
     * A person registered for a session was checked in at it: at once, or, for a person what the session asked
     * them to sign waited for, the moment they signed it. It carries the registration's, the session's and the
     * person's ids (EVT-9, AGR-6).
     */
    case RegistrationCheckedIn = 'registration.checkedIn';

    /**
     * A person completed a session: its attendance was submitted with them marked completed, or an admin
     * who manages events marked them so after. It carries the registration's, the session's and the
     * person's ids (EVT-10, SLK-12).
     */
    case RegistrationCompleted = 'registration.completed';

    /**
     * A seat at a session was offered to a place on its waitlist, for that place alone or shared with every
     * place that fits. It carries the place's and the session's ids (EVT-31).
     */
    case RegistrationWaitlistOffered = 'registration.waitlistOffered';

    // The session requests part.

    /**
     * A person asked for a program to be scheduled, or suggested a program that does not exist yet. It carries
     * the request's, the person's and the program's ids, whether it is a suggestion, and the id of the area a
     * suggestion names (EVT-17).
     */
    case SessionRequestCreated = 'sessionRequest.created';

    /**
     * A session of the program a request asked for was published, so the request ended and its person was
     * told. It carries the request's, the person's, the program's and the session's ids (EVT-17).
     */
    case SessionRequestScheduled = 'sessionRequest.scheduled';

    /**
     * An admin closed a session request, and its person was told why. It carries the request's, the
     * person's and the program's ids (EVT-17).
     */
    case SessionRequestClosed = 'sessionRequest.closed';

    // The teaching offers part.

    /**
     * A program began to need a teacher: as many people want it as the threshold says, and no session of it is
     * coming. Announced once while that lasts. It carries the program's id (EVT-18).
     */
    case ProgramTeacherNeeded = 'program.teacherNeeded';

    /**
     * A session of a program that is coming began to need a teacher: it has no instructor. Announced once
     * while that lasts. It carries the session's and the program's ids (EVT-18).
     */
    case SessionTeacherNeeded = 'session.teacherNeeded';

    /**
     * One of a program's instructors offered to teach the program or a session of it. It carries the offer's,
     * the instructor's, the program's and, for a session, the session's ids (EVT-18).
     */
    case TeachingOfferCreated = 'teachingOffer.created';

    /**
     * An admin accepted an offer to teach: the instructor was put on the session, or a draft session of the
     * program was made with them on it. It carries the offer's, the instructor's, the program's and the
     * session's ids (EVT-18).
     */
    case TeachingOfferAccepted = 'teachingOffer.accepted';

    /**
     * An admin declined an offer to teach, and the instructor was told why. It carries the offer's, the
     * instructor's and the program's ids (EVT-18).
     */
    case TeachingOfferDeclined = 'teachingOffer.declined';

    /** An instructor withdrew their offer to teach. It carries the offer's, the instructor's and the program's ids (EVT-18). */
    case TeachingOfferWithdrawn = 'teachingOffer.withdrawn';

    // The instructor applications part.

    /** A person applied to teach a program. It carries the application's, the person's and the program's ids (EVT-41). */
    case InstructorApplicationCreated = 'instructorApplication.created';

    /**
     * An admin accepted an instructor application: the person was certified to teach the program and is
     * active for it. It carries the application's, the person's and the program's ids (EVT-41).
     */
    case InstructorApplicationAccepted = 'instructorApplication.accepted';

    /**
     * An admin declined an instructor application, and the person was told why. It carries the
     * application's, the person's and the program's ids (EVT-41).
     */
    case InstructorApplicationDeclined = 'instructorApplication.declined';

    /** A person withdrew their instructor application. It carries the application's, the person's and the program's ids (EVT-41). */
    case InstructorApplicationWithdrawn = 'instructorApplication.withdrawn';

    // The instructor pay part.

    /** A person asked for a reimbursement, with the receipt. It carries the request's and the person's ids, and the session's where it names one (PAY-74). */
    case ReimbursementRequestCreated = 'reimbursementRequest.created';

    /** The treasurer approved a reimbursement request, which wrote a line owed to its person or a credit. It carries the request's and the person's ids, the session's where it names one, and `method`, the way it is paid back (PAY-76). */
    case ReimbursementRequestApproved = 'reimbursementRequest.approved';

    /** The treasurer declined a reimbursement request, with a reason. It carries the request's and the person's ids, and the session's where it names one (PAY-76). */
    case ReimbursementRequestDeclined = 'reimbursementRequest.declined';

    /** The person withdrew a reimbursement request that waited. It carries the request's and the person's ids, and the session's where it names one (PAY-74). */
    case ReimbursementRequestWithdrawn = 'reimbursementRequest.withdrawn';

    /** The treasurer voided an approved reimbursement request whose line was not paid or whose credit was not spent, with a reason. It carries the request's and the person's ids, and the session's where it names one (PAY-77). */
    case ReimbursementRequestVoided = 'reimbursementRequest.voided';

    // The closures part.

    /**
     * The board declared the organization closed for a period, the sessions of it it chose were canceled, and
     * the closure's announcement was posted with it. It carries the closure's id and its period (EVT-27).
     */
    case ClosureDeclared = 'closure.declared';

    /**
     * A closure was lifted: its announcement was ended, and a reopening announcement posted. It carries the
     * closure's id and its period (EVT-27).
     */
    case ClosureLifted = 'closure.lifted';

    // The no-shows part.

    /**
     * A registration became a no-show that counts on the ladder, when its session's attendance was
     * submitted or when a check-in changed after that. It carries the registration's, the session's and the
     * person's ids and the no-show's step (EVT-21).
     */
    case NoShowRecorded = 'noShow.recorded';

    /**
     * A person, or their guardian, appealed a no-show, and the appeal waits for an admin. It carries the
     * appeal's, the registration's and the person's ids, and never the person's words (EVT-22).
     */
    case NoShowAppealed = 'noShow.appealed';

    /**
     * An admin approved a block from registering for missed sessions, and the person is told until which
     * day it holds. It carries the block's and the person's ids (EVT-21).
     */
    case RegistrationBlockApproved = 'registrationBlock.approved';

    /**
     * An approved block from registering ended, early by an admin or when it ran out, and the person is
     * told they can register again. It carries the block's and the person's ids (EVT-21).
     */
    case RegistrationBlockEnded = 'registrationBlock.ended';

    // The reports part.

    /**
     * A report's rows left the system and were recorded as an export (REP-7): ids and counts alone, and
     * whether it was a person's download of personal data, of which the board is told (D127).
     */
    case ReportExported = 'report.exported';

    /**
     * A report schedule was made (REP-5): ids alone, and whether it sends a report that holds personal
     * data to the holders of a role, of which the board is told (D127).
     */
    case ReportScheduleCreated = 'reportSchedule.created';

    // The certifications part.

    /**
     * A certification was granted to a person, as a first grant, a renewal or a grant after it lapsed. It
     * carries the person's id, the certification's, the holding's and the grant's, how it was granted and
     * the first day of the period it gives (CERT-3, CERT-4, CERT-7).
     */
    case CertificationGranted = 'certification.granted';

    /** A person's certification was revoked. It carries the person's id, the certification's and the holding's (CERT-9). */
    case CertificationRevoked = 'certification.revoked';

    /**
     * A person's certification can be renewed now, or ends within 14 days, each announced once for a
     * period. It carries the person's id, the certification's, the holding's and the grant's that gave the
     * period, and the period's last day (CERT-8).
     */
    case CertificationExpiring = 'certification.expiring';

    /**
     * A person's certification expired and can still be renewed, announced once for a period. It carries
     * the person's id, the certification's, the holding's and the grant's that gave the period, the
     * period's last day and the last day it can be renewed (CERT-8).
     */
    case CertificationExpired = 'certification.expired';

    /**
     * What a certification carries was set, or how long one that carries permissions lasts or how it is
     * earned was changed (PRM-3, PRM-7, CERT-1). It carries the certification's id, and who caused it: the
     * person's id, or the integration key's, the other null.
     */
    case CertificationPermissionsChanged = 'certification.permissionsChanged';

    // The access part.

    /**
     * A tool session started: an allowed check at a tool opened it (ACC-9). It carries the tool session's
     * id, the tool's, the person's and the hardware's whose key opened it, how it runs, when it started and
     * its limit, `endsAt`, as the tool session's answer names it. An extension of a tool session that runs on
     * is no new tool session and announces nothing.
     */
    case ToolSessionStarted = 'toolSession.started';

    /**
     * A tool session ended, announced once whoever ended it: a scan off, the reader that opened it, a
     * stop, or its limit passing with no end heard, which a scheduled job announces (ACC-9). It carries the
     * tool session's id, the tool's, the person's and the hardware's whose key opened it, when it ended, why,
     * whether its end was heard and how long it ran, in whole seconds, as the tool session's own answer gives
     * them at that moment.
     */
    case ToolSessionEnded = 'toolSession.ended';

    /**
     * What a piece of hardware's own answer says changed, or changes by the clock now (HW-7): an act on the
     * piece, its key or its place, a session's unlock of its place, or an unlock beginning or ending. It
     * carries the piece's id and the names of the fields that changed, and no fact. A piece's own
     * subscription is delivered only those that name it, and reads its state.
     */
    case HardwareChanged = 'hardware.changed';

    // The violations part.

    /**
     * An admin recorded a violation on a person (VIO-2). It carries the violation's, the person's and the type's ids, and
     * nothing of what was written about the person.
     */
    case ViolationRecorded = 'violation.recorded';

    /** An admin withdrew a violation (VIO-8). It carries the violation's and the person's ids, and never the reason. */
    case ViolationWithdrawn = 'violation.withdrawn';

    /** The board recorded its review of a violation (VIO-5). It carries the violation's and the person's ids, and never the words. */
    case ViolationReviewed = 'violation.reviewed';

    /**
     * A recording put a person at or over a threshold of points they were not at before (VIO-4). It carries the
     * violation's and the person's ids and the threshold reached, `suspend` or `end`, and no points.
     */
    case ViolationThresholdReached = 'violation.thresholdReached';

    /**
     * What the hook is about, as the catalogue groups hooks.
     */
    public function area(): HookArea
    {
        return match ($this) {
            self::PersonCreated,
            self::PersonUpdated,
            self::PersonMerged => HookArea::People,
            self::MembershipStarted,
            self::MembershipJoined,
            self::MembershipRenewed,
            self::MembershipFirstTermStarted,
            self::MembershipPlanChanged,
            self::MembershipGraceStarted,
            self::MembershipLapsed,
            self::MembershipCanceled,
            self::MembershipEnded,
            self::MembershipSuspended,
            self::MembershipReinstated => HookArea::Membership,
            self::IntegrationQuiet,
            self::IntegrationHeard,
            self::PluginChanged,
            self::WebhookSubscriptionChanged => HookArea::Integrations,
            self::MessageBounced,
            self::MessageComplained => HookArea::Messages,
            self::SignInNewDevice,
            self::PasswordChanged,
            self::SignInAddressChanged,
            self::SecondFactorSetUp,
            self::SecondFactorRemoved,
            self::SecondFactorReset,
            self::TemporaryPasswordSet,
            self::RoleGranted,
            self::RoleEnded,
            self::RoleNeededCertificationStopped,
            self::IntegrationKeyCreated,
            self::IntegrationKeyRevoked,
            self::IntegrationKeyReplaced,
            self::BadgeEnrollmentCreated,
            self::AccessCardAssigned,
            self::AccessCardUnassigned,
            self::PersonalTokenRevoked => HookArea::SignInAndSecurity,
            // The agreements part.
            self::AgreementSigned,
            self::AgreementVersionPublished,
            self::AgreementSignAgainDue,
            self::AgreementSignatureExpiring => HookArea::People,
            // The services part.
            self::RecurringItemStarted,
            self::RecurringItemRenewed,
            self::RecurringItemExpiring,
            self::RecurringItemExpired,
            self::RecurringItemEnded,
            self::ItemWaitlistOffered => HookArea::Store,
            // The payments part.
            self::PaymentSucceeded,
            self::PaymentFailed,
            self::PaymentRefunded,
            self::PaymentDisputed,
            self::PaymentMethodExpiring => HookArea::Payments,
            // The recovery part.
            self::RecoveryCaseOpened,
            self::RecoveryCaseNeedsContact,
            self::RecoveryCaseClosed => HookArea::Payments,
            self::ReimbursementRequestCreated,
            self::ReimbursementRequestApproved,
            self::ReimbursementRequestDeclined,
            self::ReimbursementRequestWithdrawn,
            self::ReimbursementRequestVoided => HookArea::Payments,
            // The mailing lists part.
            self::MailingListSubscribed,
            self::MailingListUnsubscribed => HookArea::Messages,
            // The events part.
            self::SessionPublished,
            self::SessionChanged,
            self::SessionCanceled,
            self::SessionAttendanceDue,
            self::SessionAttendanceSubmitted => HookArea::Events,
            // The registrations part.
            self::RegistrationConfirmed,
            self::RegistrationCanceled,
            self::RegistrationCheckedIn,
            self::RegistrationCompleted,
            self::RegistrationWaitlistOffered => HookArea::Events,
            // The session requests part.
            self::SessionRequestCreated,
            self::SessionRequestScheduled,
            self::SessionRequestClosed => HookArea::Events,
            // The teaching offers part.
            self::ProgramTeacherNeeded,
            self::SessionTeacherNeeded,
            self::TeachingOfferCreated,
            self::TeachingOfferAccepted,
            self::TeachingOfferDeclined,
            self::TeachingOfferWithdrawn,
            self::InstructorApplicationCreated,
            self::InstructorApplicationAccepted,
            self::InstructorApplicationDeclined,
            self::InstructorApplicationWithdrawn => HookArea::Events,
            // The closures part.
            self::ClosureDeclared,
            self::ClosureLifted => HookArea::Events,
            // The no-shows part.
            self::NoShowRecorded,
            self::NoShowAppealed,
            self::RegistrationBlockApproved,
            self::RegistrationBlockEnded => HookArea::Events,
            // The reports part: what leaves the system is a matter of its security.
            self::ReportExported,
            self::ReportScheduleCreated => HookArea::SignInAndSecurity,
            // The certifications part.
            self::CertificationGranted,
            self::CertificationRevoked,
            self::CertificationExpiring,
            self::CertificationExpired,
            self::CertificationPermissionsChanged => HookArea::Certifications,
            // The access part.
            self::ToolSessionStarted,
            self::ToolSessionEnded,
            self::HardwareChanged => HookArea::Access,
            // The violations part.
            self::ViolationRecorded,
            self::ViolationWithdrawn,
            self::ViolationReviewed,
            self::ViolationThresholdReached => HookArea::People,
        };
    }
}
