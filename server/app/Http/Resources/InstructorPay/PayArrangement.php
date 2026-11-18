<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Enums\InstructorPay\FlatPayPer;
use App\Enums\InstructorPay\PaidHours;
use App\Enums\InstructorPay\PayArrangementType;
use App\Http\Resources\Memberships\Money;
use App\Support\InstructorPay\PayTerms;

/**
 * How the instructors of every class of a course are paid, as the API gives it (docs/design.md INS-3):
 * its type and what that type needs, every other field null. A course with no arrangement has none set,
 * its type null, which is not the same as `none`: `none` says its classes are taught unpaid, and none set
 * says nobody has said.
 */
final readonly class PayArrangement
{
    /**
     * @param  ?PayArrangementType  $type  How the instructors are paid; null for none set.
     * @param  ?Money  $amount  The amount of `flat`, `hourly` and `perAttendee`; null for any other type.
     * @param  ?FlatPayPer  $per  What a `flat` amount is for; null for any other type.
     * @param  ?PaidHours  $hours  Which hours `hourly` counts; null for any other type.
     * @param  ?int  $percent  The whole percent of the fees of `feePercent`; null for any other type.
     * @param  ?bool  $materialsFeeCounts  Whether `feePercent` counts the materials fee in the fees; null for any other type.
     */
    public function __construct(
        public ?PayArrangementType $type,
        public ?Money $amount,
        public ?FlatPayPer $per,
        public ?PaidHours $hours,
        public ?int $percent,
        public ?bool $materialsFeeCounts,
    ) {}

    /**
     * The answer for terms, or for none set.
     *
     * @param  ?PayTerms  $terms  The terms; null for none set.
     */
    public static function of(?PayTerms $terms): self
    {
        return new self(
            $terms?->type,
            $terms?->amount === null ? null : Money::of($terms->amount),
            $terms?->per,
            $terms?->hours,
            $terms?->percent,
            $terms?->materialsFeeCounts,
        );
    }
}
