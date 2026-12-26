<?php

declare(strict_types=1);

namespace App\Http\Requests\Pricing;

use App\Enums\Ledger\InvoiceLineType;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Models\People\AffiliationType;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Services\Pricing\DiscountCodeRule;
use App\Support\Api\InputRecords;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;
use App\Support\Memberships\Money;
use App\Support\Pricing\Millionths;
use App\Support\Pricing\NewDiscountCode;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of making a discount code (PAY-17): the code, its words, what it takes off,
 * exactly one of an amount and a share, and its limits, each left out for none, the affiliation type
 * it is limited to among them, and whether it applies by itself. Numbers are taken only as
 * JSON numbers.
 */
#[NamedInput('amountOff', 'moneyInput')]
#[Describes('The code a payer types: six to forty letters, digits and dashes, since a short code is soon guessed. It is kept in capitals, so it may be typed in any case.', field: 'code')]
#[Describes('What the code is, as a line it takes something off says it.', field: 'words')]
#[Describes('The type of invoice line it applies to; left out or null for any type but a donation and a line that gives money back, which no code applies to and none is made for.', field: 'lineType')]
#[Describes('A count of minor units.', field: 'amountOff.amount')]
#[Describes('An ISO 4217 currency code.', field: 'amountOff.currency')]
#[Describes('The share it takes off each line it applies to, in millionths: 250000 is a quarter. Exactly one of amountOff, which comes off once across the lines it applies to, and shareOffMillionths is sent.', field: 'shareOffMillionths', checkedBeyondRules: true)]
#[Describes('The id of the one person who may use it; left out or null for anyone.', field: 'forPersonId')]
#[Describes('How many uses it has in all; left out or null for no limit.', field: 'usesAllowed')]
#[Describes('How many uses one person has; left out or null for no limit.', field: 'usesPerPerson')]
#[Describes('The first day it may be used, in the organization\'s time zone; left out for today.', field: 'startsOn')]
#[Describes('The last day it may be used, in the organization\'s time zone, on or after the first; left out or null for no end.', field: 'endsOn', checkedBeyondRules: true)]
#[Describes('The id of the affiliation type it is limited to, such as student: a line is discounted only where the person it is for holds an affiliation of that type on the day it is priced. Left out or null for anyone. A retired type is refused as unknownReference.', field: 'affiliationTypeId')]
#[Describes('Whether it applies to people with that affiliation with no code typed, beside any code typed: where both could apply, the one that takes more off applies, never both. Only with affiliationTypeId, and never with usesAllowed or usesPerPerson. Left out for false.', field: 'appliesByItself')]
#[Example(['code' => 'SPRING-25', 'words' => 'A quarter off the first month', 'lineType' => 'membershipTerm', 'shareOffMillionths' => 250000, 'usesAllowed' => 100, 'usesPerPerson' => 1])]
#[Describes('The amount it takes off, in the organization\'s currency, where it takes an amount and not a share.', field: 'amountOff')]
final class CreateDiscountCodeRequest extends ApiRequest
{
    /** What a code is: six characters at least, so it is not soon guessed. */
    public const string CODE_PATTERN = 'regex:/^[A-Za-z0-9-]{6,40}$/';

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', self::CODE_PATTERN],
            'words' => ['required', 'string', 'min:1', 'max:200'],
            'lineType' => ['sometimes', 'nullable', Rule::enum(InvoiceLineType::class)->except(DiscountCodeRule::NEVER_DISCOUNTED)],
            'amountOff' => ['sometimes', 'array', 'min:1'],
            'amountOff.amount' => ['required_with:amountOff', 'integer:strict', 'max:'.Money::LARGEST],
            'amountOff.currency' => ['required_with:amountOff', 'string', PlanFields::CURRENCY_PATTERN],
            'shareOffMillionths' => ['sometimes', 'integer:strict', 'min:1', 'max:'.Millionths::WHOLE],
            'forPersonId' => ['sometimes', 'nullable', 'string', PlanFields::ID_PATTERN],
            'usesAllowed' => ['sometimes', 'nullable', 'integer:strict', 'min:1'],
            'usesPerPerson' => ['sometimes', 'nullable', 'integer:strict', 'min:1'],
            'startsOn' => ['sometimes', 'string', PlanFields::DAY_FORMAT],
            'endsOn' => ['sometimes', 'nullable', 'string', PlanFields::DAY_FORMAT],
            'affiliationTypeId' => ['sometimes', 'nullable', 'string', PlanFields::ID_PATTERN],
            'appliesByItself' => ['sometimes', 'boolean:strict'],
        ];
    }

    /**
     * The checks the rules cannot state: exactly one way of taking something off, and the last day on or
     * after the first, which is today where none is sent.
     *
     * @param  MembershipDays  $days  Today, in the organization's days.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(MembershipDays $days): array
    {
        return [
            'shareOffMillionths' => function (Validator $validator): void {
                if ($this->has('amountOff') === $this->has('shareOffMillionths')) {
                    $validator->errors()->add('shareOffMillionths', 'A code takes off an amount or a share: send exactly one.');
                }
            },
            'endsOn' => function (Validator $validator) use ($days): void {
                $startsOn = $this->input('startsOn', $days->today());
                $endsOn = $this->input('endsOn');
                if ($validator->errors()->isEmpty() && is_string($startsOn) && is_string($endsOn) && $endsOn < $startsOn) {
                    $validator->errors()->add('endsOn', 'A code ends on or after the day it starts.');
                }
            },
        ];
    }

    /**
     * The code to make.
     */
    public function code(): NewDiscountCode
    {
        $type = $this->validated('lineType');
        $share = $this->validated('shareOffMillionths');
        $usesAllowed = $this->validated('usesAllowed');
        $usesPerPerson = $this->validated('usesPerPerson');
        $startsOn = $this->validated('startsOn');
        $endsOn = $this->validated('endsOn');

        return new NewDiscountCode(
            code: (string) $this->validated('code'),
            words: (string) $this->validated('words'),
            lineType: is_string($type) ? InvoiceLineType::from($type) : null,
            amountOff: $this->has('amountOff') ? new Money((int) $this->validated('amountOff.amount'), (string) $this->validated('amountOff.currency')) : null,
            shareOffMillionths: is_int($share) ? $share : null,
            forPerson: InputRecords::of($this)->one('forPersonId', Person::class),
            usesAllowed: is_int($usesAllowed) ? $usesAllowed : null,
            usesPerPerson: is_int($usesPerPerson) ? $usesPerPerson : null,
            startsOn: is_string($startsOn) ? $startsOn : null,
            endsOn: is_string($endsOn) ? $endsOn : null,
            affiliationType: InputRecords::of($this)->one('affiliationTypeId', AffiliationType::class),
            appliesByItself: $this->validated('appliesByItself') === true,
        );
    }
}
