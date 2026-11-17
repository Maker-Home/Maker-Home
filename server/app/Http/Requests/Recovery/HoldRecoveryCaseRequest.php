<?php

declare(strict_types=1);

namespace App\Http\Requests\Recovery;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Services\Memberships\MembershipDays;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Validator;

/**
 * The input of holding a case of a failed payment (docs/design.md PAY-26): why, in the admin's words, and,
 * for a promise to pay, the day promised.
 */
#[Describes('Why the case is held, as the admin writes it: a hardship, or a promise to pay. The payer is not shown it.', field: 'reason')]
#[Describes('The day the payer promised to pay by, in the organization\'s time zone, today or later. The hold ends after it, and the case\'s messages start again. Left out for a hold with no day, which holds until it is released.', field: 'expectedPaymentOn', checkedBeyondRules: true)]
#[Example(['reason' => 'The payer will pay when their paycheck clears.'])]
final class HoldRecoveryCaseRequest extends ApiRequest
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
            'reason' => ['required', 'string', 'min:1', 'max:'.LedgerFields::MOST_WORDS],
            'expectedPaymentOn' => ['sometimes', 'string', LedgerFields::DAY_FORMAT],
        ];
    }

    /**
     * The check the rules cannot state: the day promised is today or later, in the organization's time zone.
     *
     * @param  MembershipDays  $days  Today.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(MembershipDays $days): array
    {
        return [
            'expectedPaymentOn' => function (Validator $validator) use ($days): void {
                $day = $this->input('expectedPaymentOn');
                if ($validator->errors()->isEmpty() && is_string($day) && $day < $days->today()) {
                    $validator->errors()->add('expectedPaymentOn', 'The day the payment is expected is today or later.');
                }
            },
        ];
    }

    /**
     * Why.
     */
    public function reason(): string
    {
        return (string) $this->validated('reason');
    }

    /**
     * The day promised, `Y-m-d`; null for none.
     */
    public function expectedPaymentOn(): ?string
    {
        $day = $this->validated('expectedPaymentOn');

        return is_string($day) ? $day : null;
    }
}
