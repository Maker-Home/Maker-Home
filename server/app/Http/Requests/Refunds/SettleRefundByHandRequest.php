<?php

declare(strict_types=1);

namespace App\Http\Requests\Refunds;

use App\Enums\PaymentReports\PaymentReportsRefundHandSettlement;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Services\Memberships\MembershipDays;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Integrations\PaymentFields;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of settling a stuck refund by hand (PAY-10, PAY-16): what the payment company's
 * own records show of it, and for one given back, the company's id for it and the day it went back.
 */
#[Example(['outcome' => 'givenBack', 'providerReference' => 're_sample_4471', 'givenBackOn' => '2030-05-04'])]
#[Describes('What the payment company\'s own records show of the refund.', field: 'outcome')]
#[Describes('The payment company\'s own id for the refund: given for one given back, and left out for one not given back.', field: 'providerReference', checkedBeyondRules: true)]
#[Describes('The day the money went back, in the organization\'s time zone, today or earlier: given for one given back, and left out for one not given back.', field: 'givenBackOn', checkedBeyondRules: true)]
final class SettleRefundByHandRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'outcome' => ['required', Rule::enum(PaymentReportsRefundHandSettlement::class)],
            'providerReference' => ['sometimes', 'string', 'min:1', 'max:'.PaymentFields::REFERENCE_MAX_LENGTH],
            'givenBackOn' => ['sometimes', 'string', LedgerFields::DAY_FORMAT],
        ];
    }

    /**
     * The checks the rules cannot state: a refund given back is given its reference and its day, one not
     * given back neither, the reference is one a company could give, and the day is today or earlier.
     *
     * @param  MembershipDays  $days  Today, in the organization's time zone.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(MembershipDays $days): array
    {
        return [
            'providerReference' => function (Validator $validator): void {
                if ($validator->errors()->isEmpty() && ($this->givenBack() !== $this->has('providerReference') || ($this->has('providerReference') && ! PaymentFields::isProviderRecordId((string) $this->input('providerReference'))))) {
                    $validator->errors()->add('providerReference', 'A refund that went through is given the company\'s id for it, and one that did not is given none.');
                }
            },
            'givenBackOn' => function (Validator $validator) use ($days): void {
                if ($validator->errors()->isEmpty() && ($this->givenBack() !== $this->has('givenBackOn') || (string) $this->input('givenBackOn') > $days->today())) {
                    $validator->errors()->add('givenBackOn', 'A refund that went through is given the day it was refunded, today or earlier, and one that did not is given none.');
                }
            },
        ];
    }

    /** The company's id for the refund; null for one not given back. */
    public function providerReference(): ?string
    {
        return $this->givenBack() ? (string) $this->validated('providerReference') : null;
    }

    /** The day it went back, `Y-m-d`; null for one not given back. */
    public function givenBackOn(): ?string
    {
        return $this->givenBack() ? (string) $this->validated('givenBackOn') : null;
    }

    /** Whether the admin states that the company gave it back. */
    private function givenBack(): bool
    {
        return $this->input('outcome') === PaymentReportsRefundHandSettlement::GivenBack->value;
    }
}
