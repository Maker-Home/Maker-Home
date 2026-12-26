<?php

declare(strict_types=1);

namespace App\Http\Requests\Charges;

use App\Enums\Payments\PaymentsHandSettlement;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Services\Memberships\MembershipDays;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Integrations\PaymentFields;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of settling a stuck charge by hand (PAY-16): what the payment company's own
 * records show of it, and for a charge taken, the company's id for it and the day it was taken.
 */
#[Example(['outcome' => 'taken', 'providerReference' => 'ch_sample_8812', 'takenOn' => '2030-05-04'])]
#[Describes('What the payment company\'s own records show of the charge.', field: 'outcome')]
#[Describes('The payment company\'s own id for the charge it took: given for a charge taken, and left out for one not taken.', field: 'providerReference', checkedBeyondRules: true)]
#[Describes('The day the payment company took it, in the organization\'s time zone, today or earlier: given for a charge taken, and left out for one not taken.', field: 'takenOn', checkedBeyondRules: true)]
final class SettleChargeByHandRequest extends ApiRequest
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
            'outcome' => ['required', Rule::enum(PaymentsHandSettlement::class)],
            'providerReference' => ['sometimes', 'string', 'min:1', 'max:'.PaymentFields::REFERENCE_MAX_LENGTH],
            'takenOn' => ['sometimes', 'string', LedgerFields::DAY_FORMAT],
        ];
    }

    /**
     * The checks the rules cannot state: a charge taken is given its reference and its day, one not
     * taken neither, the reference is one a company could give, and the day is today or earlier.
     *
     * @param  MembershipDays  $days  Today, in the organization's time zone.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(MembershipDays $days): array
    {
        return [
            'providerReference' => function (Validator $validator): void {
                if ($validator->errors()->isEmpty() && ($this->taken() !== $this->has('providerReference') || ($this->has('providerReference') && ! PaymentFields::isProviderRecordId((string) $this->input('providerReference'))))) {
                    $validator->errors()->add('providerReference', 'A charge that went through is given the company\'s id for it, and one that did not is given none.');
                }
            },
            'takenOn' => function (Validator $validator) use ($days): void {
                if ($validator->errors()->isEmpty() && ($this->taken() !== $this->has('takenOn') || (string) $this->input('takenOn') > $days->today())) {
                    $validator->errors()->add('takenOn', 'A charge that went through is given the day it was charged, today or earlier, and one that did not is given none.');
                }
            },
        ];
    }

    /** The company's id for the charge it took; null for one not taken. */
    public function providerReference(): ?string
    {
        return $this->taken() ? (string) $this->validated('providerReference') : null;
    }

    /** The day it was taken, `Y-m-d`; null for one not taken. */
    public function takenOn(): ?string
    {
        return $this->taken() ? (string) $this->validated('takenOn') : null;
    }

    /** Whether the admin states that the company took it. */
    private function taken(): bool
    {
        return self::statesTaken($this);
    }

    /**
     * Whether a request states that the company took the charge, read from its body as sent, before it is
     * checked: what the check of the write's `If-Match` takes its locks by, as the write will.
     *
     * @param  Request  $request  The request.
     */
    public static function statesTaken(Request $request): bool
    {
        return $request->input('outcome') === PaymentsHandSettlement::Taken->value;
    }
}
