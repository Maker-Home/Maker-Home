<?php

declare(strict_types=1);

namespace App\Http\Requests\LegacySubscriptions;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Services\Memberships\MembershipDays;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Validator;

/**
 * The input of recording that a legacy subscription ended at the payment company (docs/design.md PAY-56):
 * the day it ended there and the admin's note, both required.
 */
#[Describes('The day it ended at the payment company, in the organization\'s time zone, today or before.', field: 'endedOn', checkedBeyondRules: true)]
#[Describes('How the admin knows, in their own words: what the payment company showed. The member is not shown it.', field: 'note')]
#[Example(['endedOn' => '2030-01-15', 'note' => 'The payment company\'s account page shows it canceled.'])]
final class EndLegacySubscriptionRequest extends ApiRequest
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
            'endedOn' => ['required', 'string', LedgerFields::DAY_FORMAT],
            'note' => ['required', 'string', 'min:1', 'max:'.LegacySubscriptionFields::MOST_NOTE],
        ];
    }

    /**
     * The check the rules cannot state: the day is today or before, in the organization's time zone.
     *
     * @param  MembershipDays  $days  Today.
     * @return array<string, \Closure(Validator): void> The check, by the field it can fail.
     */
    public function after(MembershipDays $days): array
    {
        return [
            'endedOn' => function (Validator $validator) use ($days): void {
                $day = $this->input('endedOn');
                if ($validator->errors()->isEmpty() && is_string($day) && $day > $days->today()) {
                    $validator->errors()->add('endedOn', 'The day it ended is today or before.');
                }
            },
        ];
    }

    /**
     * The day it ended, `Y-m-d`.
     */
    public function endedOn(): string
    {
        return (string) $this->validated('endedOn');
    }

    /**
     * The admin's note.
     */
    public function note(): string
    {
        return (string) $this->validated('note');
    }
}
