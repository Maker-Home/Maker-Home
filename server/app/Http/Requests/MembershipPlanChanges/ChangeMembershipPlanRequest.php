<?php

declare(strict_types=1);

namespace App\Http\Requests\MembershipPlanChanges;

use App\Enums\Memberships\PlanChangeTimeframe;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\ExpectedTotalField;
use App\Http\Requests\Ledger\LedgerFields;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;
use App\Support\Memberships\Money;
use Illuminate\Validation\Rule;

/**
 * The input of changing a membership's plan (MEM-7, PAY-16, PAY-40, PAY-41, PAY-44): the
 * plan it moves to, for a move down how it takes effect, the day the change takes effect as the preview gave
 * it, what it charges as the preview gave it, and for a move down made now what is refunded to the payment
 * method, so a change is made only as it was shown. Whether the caller may choose that plan, whether the change is a
 * move down that needs `takesEffect`, and whether that day is still the day it takes effect, are the
 * operation's to answer.
 */
#[Example(['planId' => 'Pm3xR7cV', 'effectiveOn' => '2030-05-04', 'expectedTotal' => ['amount' => 1250, 'currency' => 'USD']])]
#[Describes('The plan to move to: one sold online, or any plan for a caller who may assign memberships.', field: 'planId')]
#[Describes('How a move down takes effect, as the caller who may make one chose: `termEnd` the day after the paid-through day with nothing given back, or `now`. Required for a move down, and refused for any other change, which takes effect at once.', field: 'takesEffect')]
#[Describes('The day the change takes effect, as previewMembershipPlanChange gave it: today for a change made now, the preview\'s atTermEnd for a move down at the end of the paid term. Checked against the clock: a day that is no longer the one the change takes effect on is refused as invalidArgument.', field: 'effectiveOn')]
#[Describes('For a move down made now, what is refunded to the payment method that paid the present term, as previewMembershipPlanChange gave it in now.refundAmount, an amount of nothing where nothing is. Required with takesEffect now, and refused with anything else. Checked against what would be refunded now: an amount that is no longer that is refused as invalidArgument.', field: 'refundAmount')]
#[Describes('A count of minor units, not below nothing.', field: 'refundAmount.amount')]
#[Describes('An ISO 4217 currency code: the organization\'s.', field: 'refundAmount.currency')]
#[Describes(ChangeMembershipPlanRequest::EXPECTED_TOTAL_WORDS, field: ExpectedTotalField::FIELD)]
#[NamedInput(ExpectedTotalField::FIELD, ExpectedTotalField::SCHEMA)]
#[Describes(ExpectedTotalField::AMOUNT_WORDS, field: ExpectedTotalField::FIELD.'.amount')]
#[Describes(ExpectedTotalField::CURRENCY_WORDS, field: ExpectedTotalField::FIELD.'.currency')]
final class ChangeMembershipPlanRequest extends ApiRequest
{
    /** What the contract says of what the change charges, as the caller was shown it. */
    public const string EXPECTED_TOTAL_WORDS = ExpectedTotalField::WORDS_BEFORE.'previewMembershipPlanChange gave it as amountDue, 0 for a move down'.ExpectedTotalField::WORDS_AFTER;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'planId' => ['required', 'string', PlanFields::ID_PATTERN],
            'takesEffect' => ['sometimes', Rule::enum(PlanChangeTimeframe::class)],
            'effectiveOn' => ['required', 'string', PlanFields::DAY_FORMAT],
            'refundAmount' => ['sometimes', 'array', 'min:1'],
            'refundAmount.amount' => ['required_with:refundAmount', 'integer:strict', 'min:0', 'max:'.Money::LARGEST],
            'refundAmount.currency' => ['required_with:refundAmount', 'string', LedgerFields::CURRENCY_PATTERN],
            ...ExpectedTotalField::rules(true),
        ];
    }

    /**
     * What the change charges, as the caller was shown it, which every change sends.
     *
     * @throws \LogicException When it is missing, which the rules never let by.
     */
    public function expectedTotal(): Money
    {
        return ExpectedTotalField::of($this) ?? throw new \LogicException('expectedTotal is required.');
    }

    /**
     * What a move down made now refunds to the payment method, as the review showed it; null where none was sent.
     */
    public function refundAmount(): ?Money
    {
        $amount = $this->validated('refundAmount');

        return is_array($amount) ? LedgerFields::money($amount) : null;
    }

    /**
     * The public id of the plan.
     */
    public function planId(): string
    {
        return (string) $this->validated('planId');
    }

    /**
     * How a move down takes effect; null where none was sent.
     */
    public function takesEffect(): ?PlanChangeTimeframe
    {
        $way = $this->validated('takesEffect');

        return is_string($way) ? PlanChangeTimeframe::from($way) : null;
    }

    /**
     * The day it takes effect, `Y-m-d`.
     */
    public function effectiveOn(): string
    {
        return (string) $this->validated('effectiveOn');
    }
}
