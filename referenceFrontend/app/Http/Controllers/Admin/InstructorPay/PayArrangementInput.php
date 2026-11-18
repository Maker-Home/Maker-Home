<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\EventPayArrangement;
use App\ApiClient\FlatPayPer;
use App\ApiClient\PaidHours;
use App\ApiClient\PayArrangement;
use App\ApiClient\PayArrangementType;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Support\Admin\FormInput;
use App\Support\Admin\MoneyAmount;
use Illuminate\Http\Request;

/**
 * The Instructor pay form, as drawn and as sent (docs/design.md INS-3). Each type with an amount has a
 * field of its own (`flatAmount`, `hourlyAmount`, `perAttendeeAmount`), so that with script off every
 * field is drawn, and only the chosen type's fields are read and sent. An amount is typed in whole units
 * of the organization's currency, which the form carries as the page drew it ({@see MoneyForms::CURRENCY}).
 * A field that cannot be read is a fault named as the operation names it (`amount`, `percent`), and
 * nothing is sent; the API judges the bounds.
 */
final readonly class PayArrangementInput
{
    /** The form's name on its page, as its refusal names it. */
    public const string FORM = 'payArrangement';

    /** The field of each type's amount. */
    public const array AMOUNTS = ['flat' => 'flatAmount', 'hourly' => 'hourlyAmount', 'perAttendee' => 'perAttendeeAmount'];

    /**
     * @param  ?PayArrangementType  $type  The type chosen; null where none could be read.
     * @param  ?int  $amount  The amount in minor units, for a type that takes one.
     * @param  ?FlatPayPer  $per  What a flat fee is for.
     * @param  ?PaidHours  $hours  Which hours are paid.
     * @param  ?int  $percent  The percent of the fees.
     * @param  ?bool  $materialsFeeCounts  Whether the materials fee is counted, for a percent of the fees.
     * @param  string  $currency  The currency the amount was typed in.
     * @param  array<string, string>  $faults  Each field that cannot be sent, as the operation names it, and what is wrong.
     */
    private function __construct(
        public ?PayArrangementType $type,
        public ?int $amount,
        public ?FlatPayPer $per,
        public ?PaidHours $hours,
        public ?int $percent,
        public ?bool $materialsFeeCounts,
        public string $currency,
        public array $faults,
    ) {}

    /**
     * The form as sent.
     *
     * @param  Request  $request  The form.
     */
    public static function from(Request $request): self
    {
        $currency = MoneyForms::currency($request);
        $faults = [];
        $type = PayArrangementType::tryFrom(FormInput::text($request, 'type'));
        $typeName = $type->value ?? '';
        $amount = null;
        if (isset(self::AMOUNTS[$typeName])) {
            $typed = trim(FormInput::text($request, self::AMOUNTS[$typeName]));
            $amount = $typed === '' ? null : MoneyAmount::minorUnits($typed, $currency);
            if ($amount === null) {
                $decimals = MoneyAmount::decimals($currency);
                $faults['amount'] = $decimals === 0 ? 'Enter a whole amount.' : 'Enter an amount, such as 25.00, with at most '.$decimals.' decimal places.';
            }
        }
        $per = $type === PayArrangementType::Flat ? FlatPayPer::tryFrom(FormInput::text($request, 'per')) : null;
        $hours = $type === PayArrangementType::Hourly ? PaidHours::tryFrom(FormInput::text($request, 'hours')) : null;
        $percent = $type === PayArrangementType::FeePercent ? FormInput::wholeNumberOf(trim(FormInput::text($request, 'percent'))) : null;
        $faults += array_filter([
            'type' => $type === null ? 'Choose a type.' : null,
            'per' => $type === PayArrangementType::Flat && $per === null ? 'Choose what it is paid for.' : null,
            'hours' => $type === PayArrangementType::Hourly && $hours === null ? 'Choose which hours are paid.' : null,
            'percent' => $type === PayArrangementType::FeePercent && $percent === null ? 'Enter a whole percent from 1 to 100.' : null,
        ]);

        return new self(
            $type,
            $amount,
            $per,
            $hours,
            $percent,
            $type === PayArrangementType::FeePercent ? FormInput::ticked($request, 'materialsFeeCounts') : null,
            $currency,
            $faults,
        );
    }

    /**
     * What the form's fields hold when it opens: the arrangement in force, and a flat fee for the class
     * where nothing is set.
     *
     * @param  PayArrangement|EventPayArrangement|null  $arrangement  The arrangement, as the API answered it; null where it was not given.
     * @return array{type: string, flatAmount: string, hourlyAmount: string, perAttendeeAmount: string, per: string, hours: string, percent: string, materialsFeeCounts: bool}
     */
    public static function drawn(PayArrangement|EventPayArrangement|null $arrangement): array
    {
        $type = $arrangement?->type;
        $typeName = $type instanceof PayArrangementType ? $type->value : PayArrangementType::Flat->value;
        $drawn = [
            'type' => $typeName,
            'flatAmount' => '',
            'hourlyAmount' => '',
            'perAttendeeAmount' => '',
            'per' => $arrangement?->per instanceof FlatPayPer ? $arrangement->per->value : FlatPayPer::ClassValue->value,
            'hours' => $arrangement?->hours instanceof PaidHours ? $arrangement->hours->value : PaidHours::Scheduled->value,
            'percent' => $arrangement?->percent === null ? '' : (string) $arrangement->percent,
            'materialsFeeCounts' => $arrangement?->materialsFeeCounts === true,
        ];
        $amount = $arrangement?->amount;
        if ($amount !== null && isset(self::AMOUNTS[$typeName])) {
            $drawn[self::AMOUNTS[$typeName]] = MoneyAmount::typed($amount->amount, $amount->currency);
        }

        return $drawn;
    }
}
