<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

use App\Support\Permissions\StartingRoles;

/**
 * The task lists of work that needs a person (QUE-1, QUE-3): the catalogue `x-catalogues.taskLists`.
 *
 * Which roles work a task list is data on the task list; the role it starts with is here, and what its
 * tasks tell of a person.
 */
enum TaskListKey: string
{
    /** A member under 18 with no guardian on record (AGE-8). */
    case GuardianMissing = 'guardianMissing';

    /** A person whose email bounces and who has no other working channel (NTF-6). */
    case Unreachable = 'unreachable';

    /** An integration key that should call regularly and has not (INT-14). */
    case GoneQuiet = 'goneQuiet';

    /** A failed job, a failed hook delivery or a plugin fault (LOG-5). */
    case SystemFaults = 'systemFaults';

    /** A security event counted past the number its type's setting gives, or a key calling from a new address (SEC-28). */
    case SecurityEvents = 'securityEvents';
    /** A member whose first term started at the limit without completing the program their plan names, until they complete it or the membership ends (MEM-24). */
    case MembersWithoutAccessYet = 'membersWithoutAccessYet';

    /** A case of a failed payment that has come to the admins (PAY-23, PAY-26). */
    case PaymentsToRecover = 'paymentsToRecover';

    /** A membership whose status at the import source does not agree with its standing here (MIG-42). */
    case SourceOutOfStep = 'sourceOutOfStep';

    /** A holding of an extra service that has expired with its unit still held (SVC-4, SVC-6). */
    case ExpiredItems = 'expiredItems';

    /** A dispute a payment company reported, waiting for an answer (PAY-11). */
    case Disputes = 'disputes';

    /** A posting the books refused for something a person must mend, one whose object was deleted there, or one that has failed until its wait reached its longest (PAY-15, QBO-5). */
    case AccountingPostings = 'accountingPostings';

    /**
     * A payment a plugin reported that matched nobody or arrived after the member moved to another method,
     * a payment kept as credit awaiting a decision, or a payment for a canceled session's registrations whose
     * refund was not made (PAY-41, PAY-54, PAY-55, PAY-59, EVT-8). The ledger part declares it, and
     * its item is the payment.
     */
    case PaymentsWithNoMember = 'paymentsWithNoMember';

    /** A registration taken with a certification on its way whose person did not earn it in time (CERT-5). */
    case CertificationNotEarned = 'certificationNotEarned';

    /** A session that ended and whose attendance was not submitted by the day it was due (EVT-24). */
    case AttendanceDue = 'attendanceDue';

    /** An instructor's request to move or cancel a session they teach, until an admin approves or declines it (EVT-11). */
    case InstructorRequests = 'instructorRequests';

    /** A block from registering for missed sessions, until an admin approves or declines it (EVT-21). */
    case NoShows = 'noShows';

    /** A program that needs a teacher, or that has unmet demand (EVT-20, REP-10). */
    case Demand = 'demand';

    /** A program that needs a teacher, or a session that is coming with no instructor (EVT-18). */
    case NeedsTeacher = 'needsTeacher';

    /** An instructor's offer to teach, until an admin accepts or declines it or its instructor withdraws it (EVT-18). */
    case TeachingOffers = 'teachingOffers';

    /** A member's instructor application, until an admin certifies the person to teach the program or declines, or the person withdraws it (EVT-41). */
    case InstructorApplications = 'instructorApplications';

    /** A line of what an instructor earned for a session, waiting for the treasurer's approval (INS-5). */
    case InstructorPay = 'instructorPay';

    /** A reimbursement request waiting for the treasurer's answer, or approved paid out and not paid yet (PAY-76). */
    case Reimbursements = 'reimbursements';

    /** A listing of a session at a place that takes it only by hand, with a post, a change or a cancel due (EVT-38). */
    case ListingsToPost = 'listingsToPost';

    /** A report sent with the Feedback button, while it is new (ADM-19). */
    case Feedback = 'feedback';

    /** A person whose points from counting violations are at or over a threshold, until the board acts or the points fall (VIO-5). */
    case ViolationsToReview = 'violationsToReview';

    /**
     * The private visibility classes of a person's fields that a task of the list tells of the person it is
     * about (SEC-10): a caller who may not see all of them for that person is not given the item. A
     * task list whose tasks tell nothing private of their person tells none, and its tasks are reached by the
     * task list's own permission.
     *
     * @return list<VisibilityClass>
     */
    public function tells(): array
    {
        return match ($this) {
            self::GuardianMissing => [VisibilityClass::Profile, VisibilityClass::Private],
            self::Unreachable => [VisibilityClass::Profile],
            self::GoneQuiet, self::SystemFaults, self::SecurityEvents => [],
            self::MembersWithoutAccessYet => [VisibilityClass::Account],
            self::PaymentsToRecover => [VisibilityClass::Money],
            self::SourceOutOfStep => [VisibilityClass::Account],
            self::ExpiredItems => [VisibilityClass::Account],
            self::Disputes => [VisibilityClass::Money],
            self::AccountingPostings => [VisibilityClass::Money],
            self::PaymentsWithNoMember => [VisibilityClass::Money],
            self::CertificationNotEarned => [],
            self::AttendanceDue => [],
            self::InstructorRequests => [],
            self::NoShows => [VisibilityClass::Account],
            self::Demand => [],
            self::NeedsTeacher => [],
            self::TeachingOffers => [],
            self::InstructorApplications => [],
            self::InstructorPay => [VisibilityClass::Money],
            self::Reimbursements => [VisibilityClass::Money],
            self::ListingsToPost => [],
            self::Feedback => [],
            self::ViolationsToReview => [VisibilityClass::Violations],
        };
    }

    /**
     * The name of the role the task list is given to when the system starts (QUE-3).
     */
    public function startingRole(): string
    {
        return match ($this) {
            self::GuardianMissing => 'Membership',
            self::Unreachable => 'Membership',
            self::GoneQuiet => 'System admin',
            self::SystemFaults => 'System admin',
            self::SecurityEvents => 'System admin',
            self::MembersWithoutAccessYet => 'Membership',
            self::PaymentsToRecover => 'Membership',
            self::SourceOutOfStep => 'Membership',
            self::ExpiredItems => 'Membership',
            self::Disputes => StartingRoles::TREASURER,
            self::AccountingPostings => StartingRoles::TREASURER,
            self::PaymentsWithNoMember => StartingRoles::TREASURER,
            self::CertificationNotEarned => 'Events',
            self::AttendanceDue => 'Events',
            self::InstructorRequests => 'Events',
            self::NoShows => 'Board member',
            self::Demand => 'Events',
            self::NeedsTeacher => 'Events',
            self::TeachingOffers => 'Events',
            self::InstructorApplications => 'Events',
            self::InstructorPay => StartingRoles::TREASURER,
            self::Reimbursements => StartingRoles::TREASURER,
            self::ListingsToPost => 'Events',
            self::Feedback => 'System admin',
            self::ViolationsToReview => 'Board member',
        };
    }
}
