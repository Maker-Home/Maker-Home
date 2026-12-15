<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

use App\Support\Permissions\StartingRoles;

/**
 * The task lists of work that needs a person (docs/design.md QUE-1, QUE-3): the catalogue
 * `x-catalogues.taskLists`. Which roles work a task list is data on the task list; the role it starts with is here,
 * and what its tasks tell of a person.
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
    // The memberships part.
    /** A member whose first term started at the limit without completing the program their plan names, until they complete it or the membership ends (MEM-24). */
    case MembersWithoutAccessYet = 'membersWithoutAccessYet';

    // The recovery part.

    /** A case of a failed payment that has come to the admins (PAY-23, PAY-26). */
    case PaymentsToRecover = 'paymentsToRecover';

    // The billing switch part.

    /** A membership whose status at the import source no longer agrees with its standing here (MIG-42). */
    case SourceOutOfStep = 'sourceOutOfStep';

    // The services part.

    /** A holding of an extra service that has expired with its unit still held (SVC-4, SVC-6). */
    case ExpiredItems = 'expiredItems';

    // The payment reports part.

    /** A dispute a payment company reported, waiting for an answer (PAY-11). */
    case Disputes = 'disputes';

    // The accounting export part.

    /** A posting the books refused for something a person must mend, one whose object was deleted there, or one that has failed until its wait reached its longest (PAY-15, QBO-5). */
    case AccountingPostings = 'accountingPostings';

    // The legacy subscriptions part.

    /**
     * A payment a plugin reported that matched nobody or arrived after the member moved to another method,
     * a payment kept as credit awaiting a decision, or a payment for a canceled session's registrations whose
     * refund was not made (PAY-41, PAY-54, PAY-55, PAY-59, R163, EVT-8). The ledger part declares it, and
     * its item is the payment.
     */
    case PaymentsWithNoMember = 'paymentsWithNoMember';

    // The registrations part.

    /** A registration taken with a certification on its way whose person did not earn it in time (CERT-5). */
    case CertificationNotEarned = 'certificationNotEarned';

    /** A session that ended and whose attendance was not submitted by the day it was due (EVT-24). */
    case AttendanceDue = 'attendanceDue';

    // The session change requests part.

    /** An instructor's request to move or cancel a session they teach, until an admin approves or declines it (EVT-11). */
    case InstructorRequests = 'instructorRequests';

    // The no-shows part.

    /** A block from registering for missed sessions, until an admin approves or declines it (EVT-21). */
    case NoShows = 'noShows';

    // The session demand part.

    /** A program that needs a teacher, or that has unmet demand (EVT-20, REP-10). */
    case Demand = 'demand';

    // The teaching offers part.

    /** A program that needs a teacher, or a session that is coming with no instructor (EVT-18). */
    case NeedsTeacher = 'needsTeacher';

    /** An instructor's offer to teach, until an admin accepts or declines it or its instructor withdraws it (EVT-18). */
    case TeachingOffers = 'teachingOffers';

    // The instructor applications part.

    /** A member's instructor application, until an admin certifies the person to teach the program or declines, or the person withdraws it (EVT-41). */
    case InstructorApplications = 'instructorApplications';

    // The instructor pay part.

    /** A line of what an instructor earned for a session, waiting for the treasurer's approval (INS-5). */
    case InstructorPay = 'instructorPay';

    // The reimbursements part.

    /** A reimbursement request waiting for the treasurer's answer, or approved paid out and not paid yet (PAY-76). */
    case Reimbursements = 'reimbursements';

    // The session listings part.

    /** A listing of a session at a place that takes it only by hand, with a post, a change or a cancel due (EVT-38). */
    case ListingsToPost = 'listingsToPost';

    // The feedback part.

    /** A report sent with the Feedback button, while it is new (ADM-19). */
    case Feedback = 'feedback';

    // The violations part.

    /** A person whose points from counting violations are at or over a threshold, until the board acts or the points fall (VIO-5). */
    case ViolationsToReview = 'violationsToReview';

    /**
     * The private visibility classes of a person's fields that a task of the list tells of the person it is
     * about (SEC-10, R106): a caller who may not see all of them for that person is not given the item. A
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
            // The memberships part.
            self::MembersWithoutAccessYet => [VisibilityClass::Account],
            // The recovery part.
            self::PaymentsToRecover => [VisibilityClass::Money],
            // The billing switch part.
            self::SourceOutOfStep => [VisibilityClass::Account],
            // The services part.
            self::ExpiredItems => [VisibilityClass::Account],
            // The payment reports part.
            self::Disputes => [VisibilityClass::Money],
            // The accounting export part.
            self::AccountingPostings => [VisibilityClass::Money],
            // The legacy subscriptions part.
            self::PaymentsWithNoMember => [VisibilityClass::Money],
            // The registrations part.
            self::CertificationNotEarned => [],
            self::AttendanceDue => [],
            // The class change requests part.
            self::InstructorRequests => [],
            // The no-shows part.
            self::NoShows => [VisibilityClass::Account],
            // The class demand part.
            self::Demand => [],
            // The teaching offers part.
            self::NeedsTeacher => [],
            self::TeachingOffers => [],
            // The instructor applications part.
            self::InstructorApplications => [],
            // The instructor pay part.
            self::InstructorPay => [VisibilityClass::Money],
            self::Reimbursements => [VisibilityClass::Money],
            // The event listings part.
            self::ListingsToPost => [],
            // The feedback part.
            self::Feedback => [],
            // The violations part.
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
            // The memberships part.
            self::MembersWithoutAccessYet => 'Membership',
            // The recovery part.
            self::PaymentsToRecover => 'Membership',
            // The billing switch part.
            self::SourceOutOfStep => 'Membership',
            // The services part.
            self::ExpiredItems => 'Membership',
            // The payment reports part.
            self::Disputes => StartingRoles::TREASURER,
            // The accounting export part.
            self::AccountingPostings => StartingRoles::TREASURER,
            // The legacy subscriptions part.
            self::PaymentsWithNoMember => StartingRoles::TREASURER,
            // The registrations part.
            self::CertificationNotEarned => 'Events',
            self::AttendanceDue => 'Events',
            // The class change requests part.
            self::InstructorRequests => 'Events',
            // The no-shows part.
            self::NoShows => 'Board member',
            // The class demand part.
            self::Demand => 'Events',
            // The teaching offers part.
            self::NeedsTeacher => 'Events',
            self::TeachingOffers => 'Events',
            // The instructor applications part.
            self::InstructorApplications => 'Events',
            // The instructor pay part.
            self::InstructorPay => StartingRoles::TREASURER,
            self::Reimbursements => StartingRoles::TREASURER,
            // The event listings part.
            self::ListingsToPost => 'Events',
            // The feedback part.
            self::Feedback => 'System admin',
            // The violations part.
            self::ViolationsToReview => 'Board member',
        };
    }
}
