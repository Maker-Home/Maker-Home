<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorPay;

use App\Enums\Ledger\LedgerOutsideMethod;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Services\Memberships\MembershipDays;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\PersonCheckedByOperation;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of recording a payment to an instructor made outside the system (docs/design.md INS-6): whom
 * it was paid to, the approved lines it covers, how it was paid, its reference, the day and a note.
 */
#[PersonCheckedByOperation('personId', 'The instructor paid is named for the money\'s record; the caller\'s permission over payments decides, and the person was never asked about.')]
#[Describes('The instructor paid.', field: 'personId')]
#[Describes('The approved lines of the instructor it covers, each not paid yet, at least one, in one currency.', field: 'earningIds')]
#[Describes('How it was paid.', field: 'method')]
#[Describes('The check\'s number or the transfer\'s reference: needed for a check and a transfer, and optional for cash.', field: 'reference', checkedBeyondRules: true)]
#[Describes('The day it was paid, in the organization\'s time zone: today or earlier.', field: 'paidOn', checkedBeyondRules: true)]
#[Describes('A note.', field: 'note')]
#[Example(['personId' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'earningIds' => ['Ie7mZx2NvR9tLb4WpY8sHd'], 'method' => 'check', 'reference' => '1042', 'paidOn' => '2030-01-15', 'note' => 'Handed over at the shop.'])]
final class RecordInstructorPaymentRequest extends ApiRequest
{
    /** The most lines one payment covers. */
    public const int MOST_LINES = 200;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'personId' => ['required', 'string', LedgerFields::ID_PATTERN],
            'earningIds' => ['required', 'list', 'min:1', 'max:'.self::MOST_LINES],
            'earningIds.*' => ['required', 'string', LedgerFields::ID_PATTERN, 'distinct'],
            'method' => ['required', Rule::enum(LedgerOutsideMethod::class)],
            'reference' => ['sometimes', 'nullable', 'string', 'min:1', 'max:'.LedgerFields::MOST_WORDS],
            'paidOn' => ['required', 'string', LedgerFields::DAY_FORMAT],
            'note' => ['sometimes', 'nullable', 'string', 'max:'.LedgerFields::MOST_WORDS],
        ];
    }

    /**
     * The checks the rules cannot state: a check and a transfer carry their reference, and a payment is
     * made today or earlier.
     *
     * @param  MembershipDays  $days  Today, in the organization's time zone.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(MembershipDays $days): array
    {
        return [
            'reference' => function (Validator $validator): void {
                if ($validator->errors()->isEmpty() && $this->input('method') !== LedgerOutsideMethod::Cash->value && ! is_string($this->input('reference'))) {
                    $validator->errors()->add('reference', 'A check and a transfer carry their reference.');
                }
            },
            'paidOn' => function (Validator $validator) use ($days): void {
                if ($validator->errors()->isEmpty() && (string) $this->input('paidOn') > $days->today()) {
                    $validator->errors()->add('paidOn', 'A payment is made today or earlier.');
                }
            },
        ];
    }

    /**
     * The instructor's public id.
     */
    public function personId(): string
    {
        return (string) $this->validated('personId');
    }

    /**
     * The lines' public ids, in the order sent.
     *
     * @return list<string>
     */
    public function earningIds(): array
    {
        return array_values(array_map(strval(...), (array) $this->validated('earningIds')));
    }

    /**
     * How it was paid.
     */
    public function howPaid(): LedgerOutsideMethod
    {
        return LedgerOutsideMethod::from((string) $this->validated('method'));
    }

    /**
     * The reference; null for none.
     */
    public function reference(): ?string
    {
        $reference = $this->validated('reference');

        return is_string($reference) ? $reference : null;
    }

    /**
     * The day it was paid, `Y-m-d`.
     */
    public function paidOn(): string
    {
        return (string) $this->validated('paidOn');
    }

    /**
     * The note; null for none.
     */
    public function note(): ?string
    {
        $note = $this->validated('note');

        return is_string($note) ? $note : null;
    }
}
