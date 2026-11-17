<?php

declare(strict_types=1);

namespace App\Http\Requests\Ledger;

use App\Http\Requests\ApiRequest;
use App\Services\Memberships\MembershipDays;
use App\Support\Contract\Describes;
use App\Support\Memberships\Money;
use Illuminate\Validation\Validator;

/**
 * The input of recording by hand money of a payment that went back outside the system (docs/design.md
 * PAY-10, PAY-11): how much, the day it went back, why, and the dispute it answers where there is one.
 */
#[Describes('How much went back: at most the payment less what its refunds gave back, or it is refused with refundTooLarge. What the payment left as credit is taken first, then what it paid of its lines.', field: 'amount')]
#[Describes('A count of minor units above nothing.', field: 'amount.amount')]
#[Describes('An ISO 4217 currency code: the payment\'s own, or it is refused with currencyRefused.', field: 'amount.currency')]
#[Describes('The day the money went back, in the organization\'s time zone: today or earlier.', field: 'givenBackOn', checkedBeyondRules: true)]
#[Describes('Why it went back, as the admin writes it.', field: 'reason')]
#[Describes('The dispute of this payment it answers, as when a chargeback was taken at the bank. Left out, it answers none. A dispute of another payment is refused with unknownReference.', field: 'disputeId')]
final class RecordOutsideRefundRequest extends ApiRequest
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
            ...LedgerFields::moneyRules('amount'),
            'givenBackOn' => ['required', 'string', LedgerFields::DAY_FORMAT],
            'reason' => ['required', 'string', 'min:1', 'max:'.LedgerFields::MOST_WORDS],
            'disputeId' => ['sometimes', 'string', LedgerFields::ID_PATTERN],
        ];
    }

    /**
     * The check the rules cannot state: money went back today or earlier.
     *
     * @param  MembershipDays  $days  Today, in the organization's time zone.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(MembershipDays $days): array
    {
        return ['givenBackOn' => function (Validator $validator) use ($days): void {
            if ($validator->errors()->isEmpty() && (string) $this->input('givenBackOn') > $days->today()) {
                $validator->errors()->add('givenBackOn', 'The refund date is today or earlier.');
            }
        }];
    }

    /**
     * How much went back.
     */
    public function amount(): Money
    {
        return LedgerFields::money((array) $this->validated('amount'));
    }

    /**
     * The day it went back, `Y-m-d`.
     */
    public function givenBackOn(): string
    {
        return (string) $this->validated('givenBackOn');
    }

    /**
     * Why.
     */
    public function reason(): string
    {
        return (string) $this->validated('reason');
    }

    /**
     * The public id of the dispute it answers; null for none.
     */
    public function disputeId(): ?string
    {
        $id = $this->validated('disputeId');

        return is_string($id) ? $id : null;
    }
}
