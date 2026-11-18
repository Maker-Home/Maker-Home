<?php

declare(strict_types=1);

namespace App\Http\Requests\ShadowBilling;

use App\Enums\ShadowBilling\ShadowChargeDifference;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\ShadowBilling\ShadowChargeFilter;
use Illuminate\Validation\Validator;

/**
 * The input of listing shadow billing's comparison (docs/design.md MIG-15): a range of days, the
 * differences a row shows, one payer, each if wanted, and the page.
 */
#[Describes('The first day listed, `Y-m-d` in the organization\'s time zone. Left out for no first day.', field: 'from')]
#[Describes('The last day listed, `Y-m-d`: not before the first. Left out for no last day.', field: 'until', checkedBeyondRules: true)]
#[Describes('Only the rows that show one of these differences, by their values with a comma between, as `amount,tax`. Left out for every row.', field: 'differences')]
#[Describes('Only the rows of this payer.', field: 'personId')]
#[Filter('from', reads: 'onDay')]
#[Filter('until', reads: 'onDay')]
#[Filter('differences')]
#[Filter('personId', reads: 'payer')]
final class ListShadowChargesRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        $difference = '(?:'.implode('|', array_map(static fn (ShadowChargeDifference $difference): string => $difference->value, ShadowChargeDifference::cases())).')';

        return [
            'from' => ['sometimes', 'string', LedgerFields::DAY_FORMAT],
            'until' => ['sometimes', 'string', LedgerFields::DAY_FORMAT],
            'differences' => ['sometimes', 'string', 'max:128', 'regex:/^'.$difference.'(?:,'.$difference.')*$/'],
            'personId' => ['sometimes', 'string', LedgerFields::ID_PATTERN],
            ...$this->pageRules(),
        ];
    }

    /**
     * The check the rules cannot state: the last day is not before the first.
     *
     * @return array<string, \Closure(Validator): void> The check, by the field it can fail.
     */
    public function after(): array
    {
        return ['until' => function (Validator $validator): void {
            $from = $this->input('from');
            $until = $this->input('until');
            if (! is_string($from) || ! is_string($until) || $validator->errors()->has('from') || $validator->errors()->has('until')) {
                return;
            }
            if ($until < $from) {
                $validator->errors()->add('until', 'The last day is on or after the first.');
            }
        }];
    }

    /**
     * What the list is kept to.
     */
    public function filter(): ShadowChargeFilter
    {
        $from = $this->validated('from');
        $until = $this->validated('until');
        $named = $this->validated('differences');
        $named = is_string($named) ? explode(',', $named) : [];
        $personId = $this->validated('personId');

        return new ShadowChargeFilter(
            is_string($from) ? $from : null,
            is_string($until) ? $until : null,
            array_values(array_filter(ShadowChargeDifference::cases(), static fn (ShadowChargeDifference $difference): bool => in_array($difference->value, $named, true))),
            is_string($personId) ? $personId : null,
        );
    }
}
