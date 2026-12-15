<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\PersonEarningStatus;
use App\ApiClient\RefundNotMadeCause;
use App\ApiClient\ReimbursementRequestState;
use App\ApiClient\SessionListingDue;
use App\ApiClient\SourceRollJudgedBy;
use App\ApiClient\SourceRollWanted;
use App\ApiClient\SourceRollWriteOutcome;
use App\ApiClient\TaskFirstTerm;
use App\ApiClient\TaskListKey;
use App\ApiClient\TaskPersonEarning;
use App\ApiClient\TaskRefundNotMade;
use App\ApiClient\TaskReimbursementRequest;
use App\ApiClient\TaskSessionListing;
use App\ApiClient\TaskSourceRoll;
use App\ApiClient\TaskSourceRollWrite;
use App\ApiClient\TaskUnitToClear;
use App\ApiClient\TaskViolationReview;

/**
 * What each task list is called on a page (docs/design.md QUE-1, QUE-3): one table, which the admin's home
 * and a task list's own page both read, with the words for one task and for several. A task list with no words
 * here, or a key a newer server sends that this frontend's client does not know, reads as its key in
 * words ({@see Words::of()}). A task about a program or a class is called by what its task list says of it.
 * A payment's task whose refund for a canceled session was not made says why, with the amount owed back.
 * A task of instructor pay says whose pay it is, how much, for which class, and where it stands. An
 * task of the task list out of step with the source says what the source should show of its person, the
 * two days paid through where both are given, whose record at the source judges them, and what the
 * hourly write of the roll last did for them. A task of the listings to post names its session and what is
 * due at its place. A task of the members without access yet names the plan, the day the first term started
 * and the program not completed. A task of Violations to review says the person's points and the threshold they reach.
 */
final class TaskListWords
{
    /** @var array<string, array{0: string, 1: string}> For each task list's key, its words for one task and for several. */
    private const array TITLES = [
        'guardianMissing' => ['Member under 18 has no guardian', 'Members under 18 have no guardian'],
        'membersWithoutAccessYet' => ['Member without access yet', 'Members without access yet'],
        'unreachable' => ['Person cannot be reached', 'People cannot be reached'],
        'goneQuiet' => ['Reader or key is offline', 'Readers or keys are offline'],
        'systemFaults' => ['System fault', 'System faults'],
        'securityEvents' => ['Security event', 'Security events'],
        'disputes' => ['Dispute to answer', 'Disputes to answer'],
        'accountingPostings' => ['Posting to mend', 'Postings to mend'],
        'paymentsToRecover' => ['Payment failed', 'Payments failed'],
        'paymentsWithNoMember' => ['Unmatched payment', 'Unmatched payments'],
        'certificationNotEarned' => ['Certification not earned', 'Certifications not earned'],
        'instructorRequests' => ['Request from an instructor', 'Requests from instructors'],
        'attendanceDue' => ['Attendance due', 'Attendance due'],
        'demand' => ['Program with unmet demand', 'Programs with unmet demand'],
        'needsTeacher' => ['Needs a teacher', 'Need a teacher'],
        'teachingOffers' => ['Offer to teach', 'Offers to teach'],
        'noShows' => ['No-show to confirm', 'No-shows to confirm'],
        'instructorApplications' => ['Instructor application', 'Instructor applications'],
        'instructorPay' => ['Instructor pay to review', 'Instructor pay to review'],
        'reimbursements' => ['Reimbursement to answer or pay', 'Reimbursements to answer or pay'],
        'sourceOutOfStep' => ['Out of step with the source', 'Out of step with the source'],
        'listingsToPost' => ['Listing to post', 'Listings to post'],
        'feedback' => ['Feedback report', 'Feedback reports'],
        'violationsToReview' => ['Violations to review', 'Violations to review'],
    ];

    /**
     * @var array<string, array<string, string>> For each task list whose tasks about one type of record are
     *                                           called apart from the same type in another task list, what an
     *                                           task about that type is called there.
     */
    private const array RECORDS = [
        'demand' => ['program' => 'A program with unmet demand'],
        'needsTeacher' => ['program' => 'A program that needs a teacher', 'event' => 'A session that needs a teacher'],
    ];

    /**
     * A task list's title for a number of tasks: the words for one, or for several.
     *
     * @param  TaskListKey|string  $key  The task list's key, as a case of the client's enum or as the text the API sent.
     * @param  int  $count  How many tasks it holds.
     */
    public static function title(TaskListKey|string $key, int $count): string
    {
        $value = $key instanceof TaskListKey ? $key->value : $key;
        $titles = self::TITLES[$value] ?? null;

        return $titles === null ? Words::of($key) : $titles[$count === 1 ? 0 : 1];
    }

    /**
     * What a task about a type of record is called in one task list, where it is called apart from the
     * same type in another; null where the task list's page says it as every task list does.
     *
     * @param  TaskListKey|string  $key  The task list's key.
     * @param  string  $type  The type of record, as the API sent it.
     */
    public static function record(TaskListKey|string $key, string $type): ?string
    {
        $value = $key instanceof TaskListKey ? $key->value : $key;

        return self::RECORDS[$value][$type] ?? null;
    }

    /**
     * What a payment's task whose refund for a canceled session was not made says (docs/design.md EVT-8,
     * QUE-3): why, with what is owed back, and what the treasurer does about it.
     *
     * @param  TaskRefundNotMade  $owed  The task's refund not made.
     */
    public static function refundNotMade(TaskRefundNotMade $owed): string
    {
        $amount = MoneyWords::money($owed->owed);

        return match ($owed->cause) {
            RefundNotMadeCause::RefundFailed => "The refund of {$amount} for a canceled session failed at the payment company. Refund it again, or record a refund made outside.",
            RefundNotMadeCause::PaidExternally => "{$amount} was paid outside this site for a canceled session. Give it back, then record a refund made outside.",
            RefundNotMadeCause::RefundRefused => "{$amount} for a canceled session could not be refunded through the payment company. Refund it, or record a refund made outside.",
            default => "{$amount} for a canceled session is not refunded yet. Refund it, or record a refund made outside.",
        };
    }

    /**
     * What a task of the list of instructor pay says (docs/design.md INS-5, INS-6, QUE-3): the
     * instructor, the line's amount and its class, and whether it waits for approval or is approved and
     * not paid yet.
     *
     * @param  TaskPersonEarning  $earning  The task's line.
     * @param  ?string  $instructor  The instructor's name; null where the task names nobody the person may see.
     */
    public static function personEarning(TaskPersonEarning $earning, ?string $instructor): string
    {
        $line = ($instructor ?? 'An instructor').': '.MoneyAmount::shown($earning->amount->amount, $earning->amount->currency).' for '.$earning->session->name;

        return $line.match ($earning->status) {
            PersonEarningStatus::Approved => ', approved, not paid',
            default => ', waiting for approval',
        };
    }

    /**
     * What a task of Violations to review says first (docs/design.md VIO-5): the person's points and the
     * threshold they reach. The newest violation's type and day stand after it on the page.
     *
     * @param  TaskViolationReview  $review  The task's facts.
     */
    public static function violationReview(TaskViolationReview $review): string
    {
        $threshold = ViolationWords::threshold($review->threshold);

        return ViolationWords::points($review->points).($threshold === null ? '' : ', '.lcfirst($threshold));
    }

    /**
     * What a reimbursement request's task of the list Reimbursements says (docs/design.md PAY-76, QUE-3): the person,
     * the amount, what it was for and its class where it names one, and whether it waits or is approved and not paid.
     *
     * @param  TaskReimbursementRequest  $asked  The task's request.
     * @param  ?string  $person  The person's name; null where the task names nobody the person may see.
     */
    public static function reimbursementRequest(TaskReimbursementRequest $asked, ?string $person): string
    {
        $amount = MoneyAmount::shown($asked->amount->amount, $asked->amount->currency);
        $about = $asked->description.($asked->session === null ? '' : ', for '.$asked->session->name);

        return $asked->state === ReimbursementRequestState::Approved
            ? ($person ?? 'Someone').': '.$amount.' paid out for '.$about.', approved, not paid'
            : ($person ?? 'Someone').' asks to be paid back '.$amount.' for '.$about;
    }

    /**
     * Whether a payment's task whose refund was not made can be refunded through the payment company
     * from here: not where it was paid outside this site.
     *
     * @param  TaskRefundNotMade  $owed  The task's refund not made.
     */
    public static function refundsHere(TaskRefundNotMade $owed): bool
    {
        return $owed->cause !== RefundNotMadeCause::PaidExternally;
    }

    /**
     * What a task of the list Members without access yet says of its member (docs/design.md MEM-24, QUE-3):
     * the plan, the day their first term started at the limit, and the program they have not completed.
     *
     * @param  TaskFirstTerm  $firstTerm  The task's membership.
     */
    public static function firstTerm(TaskFirstTerm $firstTerm): string
    {
        return $firstTerm->plan->name.'. Term started '.MembershipWords::day($firstTerm->startedOn).'; '.$firstTerm->program->name.' not completed';
    }

    /**
     * What a task of the list out of step with the source says the source should show of its person
     * (docs/design.md MIG-42): their record there active, ended, or added where there is none.
     *
     * @param  TaskSourceRoll  $roll  The task's comparison.
     */
    public static function sourceRollWanted(TaskSourceRoll $roll): string
    {
        return match ($roll->wanted) {
            SourceRollWanted::InForce => 'Should be active at the source',
            SourceRollWanted::NotInForce => 'Should be ended at the source',
            SourceRollWanted::Added => 'Not at the source',
            default => Words::of($roll->wanted),
        };
    }

    /**
     * The two days a task of the list out of step with the source compares: the last paid here and the
     * last the source gives; null unless both are given.
     *
     * @param  TaskSourceRoll  $roll  The task's comparison.
     */
    public static function sourceRollDays(TaskSourceRoll $roll): ?string
    {
        if ($roll->paidThroughHere === null || $roll->sourcePaidThrough === null) {
            return null;
        }

        return 'Paid through here '.MembershipWords::day($roll->paidThroughHere).'; at the source '.MembershipWords::day($roll->sourcePaidThrough);
    }

    /**
     * Whose record at the source a task of the list out of step with the source is judged by
     * (docs/design.md MIG-42); null where it is judged by none, as for a person not at the source.
     *
     * @param  TaskSourceRoll  $roll  The task's comparison.
     */
    public static function sourceRollJudgedBy(TaskSourceRoll $roll): ?string
    {
        return match ($roll->judgedBy) {
            null => null,
            SourceRollJudgedBy::Person => 'Judged by their own record at the source.',
            SourceRollJudgedBy::Household => 'Judged by the household\'s record at the source.',
            default => Words::of($roll->judgedBy).'.',
        };
    }

    /**
     * What the hourly write of the source's roll last did for a task's person, after the moment it did
     * it (docs/design.md MIG-26, MIG-42), with the server's detail after it where given.
     *
     * @param  TaskSourceRollWrite  $write  What it did.
     */
    public static function sourceRollWrite(TaskSourceRollWrite $write): string
    {
        $outcome = match ($write->outcome) {
            SourceRollWriteOutcome::Written => 'Written at the source',
            SourceRollWriteOutcome::WouldWrite => 'Writing is off, so nothing was sent',
            SourceRollWriteOutcome::Refused => 'The source refused it',
            SourceRollWriteOutcome::Left => 'Left for the membership role',
            default => Words::of($write->outcome),
        };

        return $write->detail === null ? $outcome.'.' : $outcome.'. '.$write->detail;
    }

    /**
     * What a task of the list "Listings to post" says (docs/design.md EVT-38, QUE-3): its session, and
     * what is due at its place.
     *
     * @param  TaskSessionListing  $listing  The task's listing.
     */
    public static function eventListing(TaskSessionListing $listing): string
    {
        $place = $listing->publisher->name;

        return $listing->session->name.': '.match ($listing->due) {
            SessionListingDue::Change => 'change at '.$place,
            SessionListingDue::Cancel => 'cancel at '.$place,
            default => 'post to '.$place,
        };
    }

    /**
     * What a task of the list "Expired services" says (docs/design.md SVC-15, QUE-3): its unit, where it
     * is, and the day it was to be cleared by.
     *
     * @param  TaskUnitToClear  $unit  The task's unit.
     */
    public static function unitToClear(TaskUnitToClear $unit): string
    {
        return 'Unit '.$unit->unitNumber.', '.$unit->location.', was to be cleared by '.MembershipWords::day($unit->clearBy).'.';
    }
}
