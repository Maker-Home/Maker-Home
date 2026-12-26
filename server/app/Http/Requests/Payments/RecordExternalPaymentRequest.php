<?php

declare(strict_types=1);

namespace App\Http\Requests\Payments;

use App\Enums\Ledger\LedgerExternalMethod;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Services\Memberships\MembershipDays;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Memberships\Money;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of recording a payment made outside the system against an invoice (PAY-12):
 * how it was paid, the amount, the day it was received and a note.
 */
#[Example(['method' => 'check', 'amount' => ['amount' => 5000, 'currency' => 'USD'], 'receivedOn' => '2030-05-04', 'note' => 'Check 1043, handed in at the front desk.'])]
#[Describes('How much was paid. What it pays beyond what the invoice owes is kept as credit to the payer.', field: 'amount')]
#[Describes('A count of minor units above nothing.', field: 'amount.amount')]
#[Describes('An ISO 4217 currency code: the organization\'s own, or it is refused with currencyRefused.', field: 'amount.currency')]
#[Describes('The day it was received, in the organization\'s time zone: today or earlier.', field: 'receivedOn', checkedBeyondRules: true)]
#[Describes('A note: the number of the check, who handed it over.', field: 'note')]
final class RecordExternalPaymentRequest extends ApiRequest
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
            'method' => ['required', Rule::enum(LedgerExternalMethod::class)],
            ...LedgerFields::moneyRules('amount'),
            'receivedOn' => ['required', 'string', LedgerFields::DAY_FORMAT],
            'note' => ['sometimes', 'nullable', 'string', 'max:'.LedgerFields::MOST_WORDS],
        ];
    }

    /**
     * The check the rules cannot state: a payment is received today or earlier.
     *
     * @param  MembershipDays  $days  Today, in the organization's time zone.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(MembershipDays $days): array
    {
        return ['receivedOn' => function (Validator $validator) use ($days): void {
            if ($validator->errors()->isEmpty() && (string) $this->input('receivedOn') > $days->today()) {
                $validator->errors()->add('receivedOn', 'A payment is received today or earlier.');
            }
        }];
    }

    /** How it was paid. */
    public function howPaid(): LedgerExternalMethod
    {
        return LedgerExternalMethod::from((string) $this->validated('method'));
    }

    /** How much. */
    public function amount(): Money
    {
        return LedgerFields::money((array) $this->validated('amount'));
    }

    /** The day it was received, `Y-m-d`. */
    public function receivedOn(): string
    {
        return (string) $this->validated('receivedOn');
    }

    /** The note; null for none. */
    public function note(): ?string
    {
        $note = $this->validated('note');

        return is_string($note) ? $note : null;
    }
}
