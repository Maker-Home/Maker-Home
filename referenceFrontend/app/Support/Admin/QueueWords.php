<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\EventListingDue;
use App\ApiClient\HeldType;
use App\ApiClient\InstructorEarningStatus;
use App\ApiClient\QueueItemEventListing;
use App\ApiClient\QueueItemHeld;
use App\ApiClient\QueueItemInstructorEarning;
use App\ApiClient\QueueItemRefundNotMade;
use App\ApiClient\QueueItemSourceRoll;
use App\ApiClient\QueueItemSourceRollWrite;
use App\ApiClient\QueueKey;
use App\ApiClient\RefundNotMadeCause;
use App\ApiClient\SourceRollJudgedBy;
use App\ApiClient\SourceRollWanted;
use App\ApiClient\SourceRollWriteOutcome;

/**
 * What each queue is called on a page (docs/design.md QUE-1, QUE-3): one table, which the admin's home
 * and a queue's own page both read, with the words for one item and for several. A queue with no words
 * here, or a key a newer server sends that this frontend's client does not know, reads as its key in
 * words ({@see Words::of()}). An item about a course or a class is called by what its queue says of it.
 * A payment's item whose refund for a canceled event was not made says why, with the amount owed back.
 * An item of instructor pay says whose pay it is, how much, for which class, and where it stands. An
 * item of the queue out of step with the source says what the source should show of its person, the
 * two days paid through where both are given, whose record at the source judges them, and what the
 * hourly write of the roll last did for them. An item of the listings to post names its event and what is
 * due at its place. An item of the Leaving queue says how many of each type of thing its person still holds.
 */
final class QueueWords
{
    /** @var array<string, array{0: string, 1: string}> For each queue's key, its words for one item and for several. */
    private const array TITLES = [
        'guardianMissing' => ['Member under 18 has no guardian', 'Members under 18 have no guardian'],
        'unreachable' => ['Person cannot be reached', 'People cannot be reached'],
        'goneQuiet' => ['Reader or key is offline', 'Readers or keys are offline'],
        'systemFaults' => ['System fault', 'System faults'],
        'securityEvents' => ['Security event', 'Security events'],
        'disputes' => ['Dispute to answer', 'Disputes to answer'],
        'paymentsToRecover' => ['Payment failed', 'Payments failed'],
        'paymentsWithNoMember' => ['Unmatched payment', 'Unmatched payments'],
        'certificationNotEarned' => ['Certification not earned', 'Certifications not earned'],
        'instructorRequests' => ['Request from an instructor', 'Requests from instructors'],
        'attendanceDue' => ['Attendance due', 'Attendance due'],
        'classDemand' => ['Course not meeting demand', 'Courses not meeting demand'],
        'needsTeacher' => ['Needs a teacher', 'Need a teacher'],
        'teachingOffers' => ['Offer to teach', 'Offers to teach'],
        'noShows' => ['No-show to confirm', 'No-shows to confirm'],
        'instructorApplications' => ['Instructor application', 'Instructor applications'],
        'instructorPay' => ['Instructor pay to review', 'Instructor pay to review'],
        'sourceOutOfStep' => ['Out of step with the source', 'Out of step with the source'],
        'listingsToPost' => ['Listing to post', 'Listings to post'],
    ];

    /**
     * @var array<string, array<string, string>> For each queue whose items about one type of record are
     *                                           called apart from the same type in another queue, what an
     *                                           item about that type is called there.
     */
    private const array RECORDS = [
        'classDemand' => ['course' => 'A course not meeting demand'],
        'needsTeacher' => ['course' => 'A course that needs a teacher', 'event' => 'A class that needs a teacher'],
    ];

    /**
     * A queue's title for a number of items: the words for one, or for several.
     *
     * @param  QueueKey|string  $key  The queue's key, as a case of the client's enum or as the text the API sent.
     * @param  int  $count  How many items it holds.
     */
    public static function title(QueueKey|string $key, int $count): string
    {
        $value = $key instanceof QueueKey ? $key->value : $key;
        $titles = self::TITLES[$value] ?? null;

        return $titles === null ? Words::of($key) : $titles[$count === 1 ? 0 : 1];
    }

    /**
     * What an item about a type of record is called in one queue, where it is called apart from the
     * same type in another; null where the queue's page says it as every queue does.
     *
     * @param  QueueKey|string  $key  The queue's key.
     * @param  string  $type  The type of record, as the API sent it.
     */
    public static function record(QueueKey|string $key, string $type): ?string
    {
        $value = $key instanceof QueueKey ? $key->value : $key;

        return self::RECORDS[$value][$type] ?? null;
    }

    /**
     * What a payment's item whose refund for a canceled event was not made says (docs/design.md EVT-8,
     * QUE-3): why, with what is owed back, and what the treasurer does about it.
     *
     * @param  QueueItemRefundNotMade  $owed  The item's refund not made.
     */
    public static function refundNotMade(QueueItemRefundNotMade $owed): string
    {
        $amount = MoneyWords::money($owed->owed);

        return match ($owed->cause) {
            RefundNotMadeCause::RefundFailed => "The refund of {$amount} for a canceled event failed at the payment company. Refund it again, or record a refund made outside.",
            RefundNotMadeCause::PaidOutside => "{$amount} was paid outside this site for a canceled event. Give it back, then record a refund made outside.",
            RefundNotMadeCause::RefundRefused => "{$amount} for a canceled event could not be refunded through the payment company. Refund it, or record a refund made outside.",
            default => "{$amount} for a canceled event is not refunded yet. Refund it, or record a refund made outside.",
        };
    }

    /**
     * What an item of the queue of instructor pay says (docs/design.md INS-5, INS-6, QUE-3): the
     * instructor, the line's amount and its class, whether it waits for approval, is approved and not
     * paid yet, or is paid, and whether its instructor's question waits for an answer (INS-7).
     *
     * @param  QueueItemInstructorEarning  $earning  The item's line.
     * @param  ?string  $instructor  The instructor's name; null where the item names nobody the person may see.
     */
    public static function instructorEarning(QueueItemInstructorEarning $earning, ?string $instructor): string
    {
        $line = ($instructor ?? 'An instructor').': '.MoneyAmount::shown($earning->amount->amount, $earning->amount->currency).' for '.$earning->eventTitle;

        return $line.match ($earning->status) {
            InstructorEarningStatus::Approved => ', approved, not paid',
            InstructorEarningStatus::Paid => ', paid',
            default => ', waiting for approval',
        }.($earning->questioned ? ', with a question' : '');
    }

    /**
     * Whether a payment's item whose refund was not made can be refunded through the payment company
     * from here: not where it was paid outside this site.
     *
     * @param  QueueItemRefundNotMade  $owed  The item's refund not made.
     */
    public static function refundsHere(QueueItemRefundNotMade $owed): bool
    {
        return $owed->cause !== RefundNotMadeCause::PaidOutside;
    }

    /**
     * What an item of the queue out of step with the source says the source should show of its person
     * (docs/design.md MIG-42): their record there active, ended, or added where there is none.
     *
     * @param  QueueItemSourceRoll  $roll  The item's comparison.
     */
    public static function sourceRollWanted(QueueItemSourceRoll $roll): string
    {
        return match ($roll->wanted) {
            SourceRollWanted::InForce => 'Should be active at the source',
            SourceRollWanted::NotInForce => 'Should be ended at the source',
            SourceRollWanted::Added => 'Not at the source',
            default => Words::of($roll->wanted),
        };
    }

    /**
     * The two days an item of the queue out of step with the source compares: the last paid here and the
     * last the source gives; null unless both are given.
     *
     * @param  QueueItemSourceRoll  $roll  The item's comparison.
     */
    public static function sourceRollDays(QueueItemSourceRoll $roll): ?string
    {
        if ($roll->paidThroughHere === null || $roll->sourcePaidThrough === null) {
            return null;
        }

        return 'Paid through here '.MembershipWords::day($roll->paidThroughHere).'; at the source '.MembershipWords::day($roll->sourcePaidThrough);
    }

    /**
     * Whose record at the source an item of the queue out of step with the source is judged by
     * (docs/design.md MIG-42); null where it is judged by none, as for a person not at the source.
     *
     * @param  QueueItemSourceRoll  $roll  The item's comparison.
     */
    public static function sourceRollJudgedBy(QueueItemSourceRoll $roll): ?string
    {
        return match ($roll->judgedBy) {
            null => null,
            SourceRollJudgedBy::Person => 'Judged by their own record at the source.',
            SourceRollJudgedBy::Household => 'Judged by the household\'s record at the source.',
            default => Words::of($roll->judgedBy).'.',
        };
    }

    /**
     * What the hourly write of the source's roll last did for an item's person, after the moment it did
     * it (docs/design.md MIG-26, MIG-42), with the server's detail after it where given.
     *
     * @param  QueueItemSourceRollWrite  $write  What it did.
     */
    public static function sourceRollWrite(QueueItemSourceRollWrite $write): string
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
     * What an item of the queue "Listings to post" says (docs/design.md EVT-38, QUE-3): its event, and
     * what is due at its place.
     *
     * @param  QueueItemEventListing  $listing  The item's listing.
     */
    public static function eventListing(QueueItemEventListing $listing): string
    {
        $place = $listing->publisher->name;

        return $listing->eventTitle.': '.match ($listing->due) {
            EventListingDue::Change => 'change at '.$place,
            EventListingDue::Cancel => 'cancel at '.$place,
            default => 'post to '.$place,
        };
    }

    /**
     * What an item of the Leaving queue says its person still holds (docs/design.md MEM-19): each type's
     * count with its words, in the order the server gives them; null where it holds nothing to say.
     *
     * @param  list<QueueItemHeld>|null  $held  The item's counts, by type.
     */
    public static function held(?array $held): ?string
    {
        if ($held === null || $held === []) {
            return null;
        }
        $parts = array_map(static fn (QueueItemHeld $one): string => self::heldPart($one), $held);
        $last = array_pop($parts);

        return 'Still holds: '.($parts === [] ? $last : implode(', ', $parts).' and '.$last).'.';
    }

    /**
     * One type's count of what a leaving person still holds, with its words for one or for several; a
     * type this frontend does not know reads as its key in words.
     *
     * @param  QueueItemHeld  $one  The count of one type.
     */
    private static function heldPart(QueueItemHeld $one): string
    {
        $several = $one->count !== 1;
        $words = match ($one->type) {
            HeldType::Unit => $several ? 'units of a service' : 'unit of a service',
            HeldType::Registration => $several ? 'coming registrations' : 'coming registration',
            HeldType::Phone => $several ? 'phones with their badge' : 'phone with their badge',
            HeldType::InstructorDuty => $several ? 'coming classes they teach' : 'coming class they teach',
            HeldType::AccessCard => $several ? 'access cards' : 'access card',
            default => Words::of($one->type),
        };

        return $one->count.' '.$words;
    }
}
