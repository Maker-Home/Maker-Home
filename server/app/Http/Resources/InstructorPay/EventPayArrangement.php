<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Enums\InstructorPay\FlatPayPer;
use App\Enums\InstructorPay\PaidHours;
use App\Enums\InstructorPay\PayArrangementType;
use App\Http\Resources\Memberships\Money;

/**
 * How the instructors of a class are paid, as the API gives it (docs/design.md INS-3), worked out when
 * asked and never stored: the class's own arrangement, or else its course's, its type and what that type
 * needs, every other field null. With neither it has none set, its type null, which is not the same as
 * `none`: `none` says the class is taught unpaid, and none set says nobody has said.
 *
 * Its shares divide what belongs to the class as a whole, a set amount, pay by the head and a share of the
 * fees, among its instructors; pay by the hour is not divided. The shares stored are in force while they
 * name exactly the people who teach the class. Where none are stored, or the people who teach it have
 * changed since, each instructor has an equal part: 100 divided among them in whole percents, the points
 * left over going one each in an order that a change of a name does not move. Once its attendance is
 * submitted, a class answers the arrangement and the shares in force at that moment, `fromCourse` and
 * `sharesEqual` as they were then, whatever its course or its instructors say since.
 */
final readonly class EventPayArrangement
{
    /**
     * @param  ?PayArrangementType  $type  How the instructors are paid; null for none set.
     * @param  ?Money  $amount  The amount of `flat`, `hourly` and `perAttendee`; null for any other type.
     * @param  ?FlatPayPer  $per  What a `flat` amount is for; null for any other type.
     * @param  ?PaidHours  $hours  Which hours `hourly` counts; null for any other type.
     * @param  ?int  $percent  The whole percent of the fees of `feePercent`; null for any other type.
     * @param  ?bool  $materialsFeeCounts  Whether `feePercent` counts the materials fee in the fees; null for any other type.
     * @param  bool  $fromCourse  Whether the arrangement is its course's, the class stating none of its own; false for one of its own and for none set.
     * @param  list<PayShare>  $shares  Each instructor of the class with their percent as in force, in the class's order, or those who taught it when its attendance was submitted; empty where nobody teaches it.
     * @param  bool  $sharesEqual  Whether the shares are equal parts, none being stored or those stored no longer naming exactly the people who teach it.
     */
    public function __construct(
        public ?PayArrangementType $type,
        public ?Money $amount,
        public ?FlatPayPer $per,
        public ?PaidHours $hours,
        public ?int $percent,
        public ?bool $materialsFeeCounts,
        public bool $fromCourse,
        public array $shares,
        public bool $sharesEqual,
    ) {}
}
