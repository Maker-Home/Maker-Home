<?php

declare(strict_types=1);

namespace App\Http\Requests\Pricing;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Services\Memberships\MembershipDays;
use App\Support\Contract\Describes;
use App\Support\Pricing\Millionths;
use Illuminate\Validation\Validator;

/**
 * The input of adding a rate of a tax to a class (docs/design.md PAY-66): the tax's name, its rate in
 * millionths and the day it starts. A rate of a tax the class has takes over from its own day.
 */
#[Describes('The tax\'s name, as an invoice shows it. A rate of a name the class already has takes over from its own day.', field: 'name')]
#[Describes('The rate, a whole count of millionths: 7.5% is 75000. A rate of 0 ends the tax from its day.', field: 'rateMillionths')]
#[Describes('The first day the rate is in force, in the organization\'s time zone: today or later, and not a day another rate of the same tax starts on.', field: 'startsOn', checkedBeyondRules: true)]
final class AddTaxRateRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:100'],
            'rateMillionths' => ['required', 'integer:strict', 'min:0', 'max:'.Millionths::WHOLE],
            'startsOn' => ['required', 'string', PlanFields::DAY_FORMAT],
        ];
    }

    /**
     * The check the rules cannot state: a rate starts today or later. That no rate of the same tax starts
     * on the same day is the tax table's to answer.
     *
     * @param  MembershipDays  $days  Today, in the organization's days.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(MembershipDays $days): array
    {
        return ['startsOn' => function (Validator $validator) use ($days): void {
            $startsOn = $this->input('startsOn');
            if ($validator->errors()->isEmpty() && is_string($startsOn) && $startsOn < $days->today()) {
                $validator->errors()->add('startsOn', 'A rate starts today or later: a price already worked out never changes.');
            }
        }];
    }

    /**
     * The tax's name.
     */
    public function name(): string
    {
        return (string) $this->validated('name');
    }

    /**
     * The rate, in millionths.
     */
    public function rateMillionths(): int
    {
        return (int) $this->validated('rateMillionths');
    }

    /**
     * The first day it is in force, `Y-m-d`.
     */
    public function startsOn(): string
    {
        return (string) $this->validated('startsOn');
    }
}
