<?php

declare(strict_types=1);

namespace App\Http\Requests\Refunds;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Services\Memberships\MembershipDays;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\PartOf;
use App\Support\Memberships\Money;
use Illuminate\Validation\Validator;

/**
 * The input of recording by hand money of a payment that went back outside the system (PAY-10,
 * PAY-11): how much, the day it went back, why, and the dispute it answers where there is one.
 */
#[Example(['amount' => ['amount' => 2500, 'currency' => 'USD'], 'givenBackOn' => '2030-05-04', 'reason' => 'Class canceled for lack of an instructor.'])]
#[Describes('How much went back: at most the payment less what its refunds gave back, or it is refused with refundTooLarge. Where lines are named it comes off those lines alone; left out, what the payment left as credit is taken first, then what it paid of its lines.', field: 'amount')]
#[Describes('A count of minor units above nothing.', field: 'amount.amount')]
#[Describes('An ISO 4217 currency code: the payment\'s own, or it is refused with currencyRefused.', field: 'amount.currency')]
#[Describes('The day the money went back, in the organization\'s time zone: today or earlier.', field: 'givenBackOn', checkedBeyondRules: true)]
#[Describes('Why it went back, as the admin writes it.', field: 'reason')]
#[Describes('What went back of each line the payment paid, adding up to the amount: it comes off these lines and no other, and none of the payment\'s credit. Left out, the credit is taken first, then the lines in the order the payment paid them. Each line is named once, and what goes back of them adds up to the amount.', field: 'lines', checkedBeyondRules: true)]
#[Describes('A line the payment paid, or it is refused with unknownReference.', field: 'lines.*.lineId')]
#[Describes('What went back of it, tax included, a count of minor units above nothing: at most what is left of it to refund, or it is refused with refundTooLarge.', field: 'lines.*.amount')]
#[Describes('The dispute of this payment it answers, as when a chargeback was taken at the bank. Left out, it answers none. A dispute of another payment is refused with unknownReference.', field: 'disputeId')]
#[PartOf('lines.*.lineId', 'paymentId')]
final class RecordExternalRefundRequest extends ApiRequest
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
            ...LedgerFields::refundLineRules(),
        ];
    }

    /**
     * The checks the rules cannot state: money went back today or earlier, and each line is named once,
     * with what went back of them adding up to the amount.
     *
     * @param  MembershipDays  $days  Today, in the organization's time zone.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(MembershipDays $days): array
    {
        return [
            'givenBackOn' => function (Validator $validator) use ($days): void {
                if ($validator->errors()->isEmpty() && (string) $this->input('givenBackOn') > $days->today()) {
                    $validator->errors()->add('givenBackOn', 'The refund date is today or earlier.');
                }
            },
            'lines' => LedgerFields::refundLinesCheck($this),
        ];
    }

    /** How much went back. */
    public function amount(): Money
    {
        return LedgerFields::money((array) $this->validated('amount'));
    }

    /** The day it went back, `Y-m-d`. */
    public function givenBackOn(): string
    {
        return (string) $this->validated('givenBackOn');
    }

    /** Why. */
    public function reason(): string
    {
        return (string) $this->validated('reason');
    }

    /**
     * What went back of each line named; null where none is named, for the credit first, then the lines.
     *
     * @return ?list<array{lineId: string, amount: int}>
     */
    public function lines(): ?array
    {
        $lines = $this->validated('lines');

        return LedgerFields::refundLines(is_array($lines) ? $lines : null);
    }

    /** The public id of the dispute it answers; null for none. */
    public function disputeId(): ?string
    {
        $id = $this->validated('disputeId');

        return is_string($id) ? $id : null;
    }
}
