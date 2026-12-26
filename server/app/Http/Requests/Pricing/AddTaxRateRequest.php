<?php

declare(strict_types=1);

namespace App\Http\Requests\Pricing;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Services\Memberships\MembershipDays;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Pricing\Millionths;
use Illuminate\Validation\Validator;

/**
 * The input of adding a rate of a tax to a class (PAY-66): the tax's name, its rate in
 * millionths and the day it starts. A rate of a tax the class has takes over from its own day, and one for
 * the same day corrects it.
 */
#[Example(['name' => 'Sales tax', 'rateMillionths' => 75000, 'startsOn' => '2031-01-01'])]
#[Describes('The tax\'s name, as an invoice shows it, with no space or line feed at either end. A rate of a name the class already has takes over from its own day, and is given that name exactly: a name that differs from one the class has only by case is refused.', field: 'name', checkedBeyondRules: true)]
#[Describes('The rate, a whole count of millionths: 7.5% is 75000. A rate of 0 ends the tax from its day.', field: 'rateMillionths')]
#[Describes('The first day the rate is in force, in the organization\'s time zone: today or later. A rate for a day another rate of the same tax starts on corrects that rate, which is no longer charged.', field: 'startsOn', checkedBeyondRules: true)]
final class AddTaxRateRequest extends ApiRequest
{
    /** What a tax's name is: no space at either end, and no line feed in it. */
    private const string NAME_PATTERN = '^\\S(.*\\S)?$';

    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:100', 'regex:/'.self::NAME_PATTERN.'/'],
            'rateMillionths' => ['required', 'integer:strict', 'min:0', 'max:'.Millionths::WHOLE],
            'startsOn' => ['required', 'string', PlanFields::DAY_FORMAT],
        ];
    }

    /**
     * The checks the rules cannot state: a rate starts today or later; and the name's pattern is run with
     * `D`, so a line feed at its end is refused as the contract's pattern refuses it, where the rule's `$`
     * lets it through. That a name differs from one the class has only by case is the tax table's to
     * answer.
     *
     * @param  MembershipDays  $days  Today, in the organization's days.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(MembershipDays $days): array
    {
        return ['name' => function (Validator $validator): void {
            $name = $this->input('name');
            if (is_string($name) && preg_match('/'.self::NAME_PATTERN.'/D', $name) !== 1) {
                $validator->errors()->add('name', 'A tax\'s name has no space or line feed at either end.');
            }
        }, 'startsOn' => function (Validator $validator) use ($days): void {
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
