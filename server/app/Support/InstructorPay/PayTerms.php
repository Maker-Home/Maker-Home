<?php

declare(strict_types=1);

namespace App\Support\InstructorPay;

use App\Enums\InstructorPay\FlatPayPer;
use App\Enums\InstructorPay\PaidHours;
use App\Enums\InstructorPay\PayArrangementType;
use App\Support\Memberships\Money;

/**
 * What a pay arrangement says (docs/design.md INS-3): its type and what that type needs, and nothing it
 * does not. An amount for `flat`, `hourly` and `perAttendee`; for `flat`, what the amount is for; for
 * `hourly`, which hours are counted; for `feePercent`, the percent and whether the materials fee counts.
 * Every other value is null. The form requests hold the shape to this before a service is given it.
 */
final readonly class PayTerms
{
    /**
     * @param  PayArrangementType  $type  How the instructors are paid.
     * @param  ?Money  $amount  The amount, in minor units with its currency, for a type that states one; null otherwise.
     * @param  ?FlatPayPer  $per  What a set amount is for; null for any other type.
     * @param  ?PaidHours  $hours  Which hours are counted by the hour; null for any other type.
     * @param  ?int  $percent  The whole percent of the fees, 1 to 100; null for any other type.
     * @param  ?bool  $materialsFeeCounts  Whether the materials fee is counted in the fees; null for any other type.
     */
    public function __construct(
        public PayArrangementType $type,
        public ?Money $amount = null,
        public ?FlatPayPer $per = null,
        public ?PaidHours $hours = null,
        public ?int $percent = null,
        public ?bool $materialsFeeCounts = null,
    ) {}

    /**
     * The columns an arrangement keeps these terms in.
     *
     * @return array{type: string, amount: ?int, currency: ?string, per: ?string, hours: ?string, percent: ?int, materials_fee_counts: ?bool}
     */
    public function columns(): array
    {
        return [
            'type' => $this->type->value,
            'amount' => $this->amount?->amount,
            'currency' => $this->amount?->currency,
            'per' => $this->per?->value,
            'hours' => $this->hours?->value,
            'percent' => $this->percent,
            'materials_fee_counts' => $this->materialsFeeCounts,
        ];
    }
}
