<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Enums\InstructorPay\PaidHours;
use App\Enums\InstructorPay\PayArrangementType;
use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Example;
use App\Support\InstructorPay\PayTerms;

/**
 * How the instructors of every session of a program are paid, as the API gives it (INS-3):
 * its type and what that type needs, every other field null. A program with no arrangement has none set,
 * its type null, which is not the same as `none`: `none` says its sessions are taught unpaid, and none set
 * says nobody has said.
 */
#[Example(['type' => 'feePercent', 'hours' => null, 'percent' => 70, 'materialsFeeCounts' => false])]
final readonly class PayArrangement
{
    /**
     * @param  ?PayArrangementType  $type  How the instructors are paid; null for none set.
     * @param  ?Money  $amount  The amount of `flat`, which is for the session, `hourly` and `perAttendee`; null for any other type.
     * @param  ?PaidHours  $hours  Which hours `hourly` counts; null for any other type.
     * @param  ?int  $percent  The whole percent of the fees of `feePercent`; null for any other type.
     * @param  ?bool  $materialsFeeCounts  Whether `feePercent` counts the materials fee in the fees; null for any other type.
     */
    public function __construct(
        public ?PayArrangementType $type,
        public ?Money $amount,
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
            $terms?->hours,
            $terms?->percent,
            $terms?->materialsFeeCounts,
        );
    }
}
