<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Enums\InstructorPay\PaidHours;
use App\Enums\InstructorPay\PayArrangementType;
use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Example;

/**
 * How the instructors of a session are paid, as the API gives it (INS-3), worked out when
 * asked and never stored: the session's own arrangement, or else its program's, its type and what that type
 * needs, every other field null. With neither it has none set, its type null, which is not the same as
 * `none`: `none` says the session is taught unpaid, and none set says nobody has said.
 *
 * Its shares divide what belongs to the session as a whole, a set amount, pay by the head and a share of the
 * fees, among its instructors; pay by the hour is not divided. The shares stored are in force while they
 * name exactly the people who teach the session. Where none are stored, or the people who teach it have
 * changed since, each instructor has an equal part: 100 divided among them in whole percents, the points
 * left over going one each in an order that a change of a name does not move. Once its attendance is
 * submitted, a session answers the arrangement and the shares in force at that moment, `fromProgram` and
 * `sharesEqual` as they were then, whatever its program or its instructors say since.
 */
#[Example(['type' => 'feePercent', 'hours' => null, 'percent' => 70, 'materialsFeeCounts' => false, 'fromProgram' => true, 'sharesEqual' => true])]
final readonly class SessionPayArrangement
{
    /**
     * @param  ?PayArrangementType  $type  How the instructors are paid; null for none set.
     * @param  ?Money  $amount  The amount of `flat`, which is for the session, `hourly` and `perAttendee`; null for any other type.
     * @param  ?PaidHours  $hours  Which hours `hourly` counts; null for any other type.
     * @param  ?int  $percent  The whole percent of the fees of `feePercent`; null for any other type.
     * @param  ?bool  $materialsFeeCounts  Whether `feePercent` counts the materials fee in the fees; null for any other type.
     * @param  bool  $fromProgram  Whether the arrangement is its program's, the session stating none of its own; false for one of its own and for none set.
     * @param  list<PayShare>  $shares  Each instructor of the session with their percent as in force, in the session's order, or those who taught it when its attendance was submitted; empty where nobody teaches it.
     * @param  bool  $sharesEqual  Whether the shares are equal parts, none being stored or those stored not naming exactly the people who teach it now.
     */
    public function __construct(
        public ?PayArrangementType $type,
        public ?Money $amount,
        public ?PaidHours $hours,
        public ?int $percent,
        public ?bool $materialsFeeCounts,
        public bool $fromProgram,
        public array $shares,
        public bool $sharesEqual,
    ) {}
}
