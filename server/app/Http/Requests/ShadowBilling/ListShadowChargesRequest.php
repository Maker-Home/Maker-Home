<?php

declare(strict_types=1);

namespace App\Http\Requests\ShadowBilling;

use App\Enums\ShadowBilling\ShadowChargeDifference;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\DayRangeFields;
use App\Http\Requests\Ledger\LedgerFields;
use App\Http\Requests\PagedRequest;
use App\Services\Lists\DayRanges;
use App\Support\Contract\DayRange;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\ShadowBilling\ShadowChargeFilter;
use Illuminate\Validation\Validator;

/**
 * The input of listing shadow billing's comparison (docs/design.md MIG-15): a range of days, or a preset
 * of them, the differences a row shows, one payer, each if wanted, and the page.
 */
#[Describes('The first day listed, `Y-m-d` in the organization\'s time zone. Left out for no first day.', field: 'from')]
#[Describes('The last day listed, `Y-m-d`: not before the first. Left out for no last day.', field: 'until', checkedBeyondRules: true)]
#[Describes(DayRange::DESCRIPTION, field: 'datePreset', checkedBeyondRules: true)]
#[Describes('Only the rows that show one of these differences, by their values with a comma between, as `amount,tax`. Left out for every row.', field: 'differences')]
#[Describes('Only the rows of this payer.', field: 'personId')]
#[Filter('from', reads: 'onDay')]
#[Filter('until', reads: 'onDay')]
#[Filter('datePreset', reads: 'onDay')]
#[Filter('differences')]
#[Filter('personId', reads: 'payer')]
#[DayRange(from: 'from', to: 'until', preset: 'datePreset', moments: false)]
final class ListShadowChargesRequest extends ApiRequest
{
    use DayRangeFields;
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
            ...$this->presetRules(),
            'differences' => ['sometimes', 'string', 'max:128', 'regex:/^'.$difference.'(?:,'.$difference.')*$/'],
            'personId' => ['sometimes', 'string', LedgerFields::ID_PATTERN],
            ...$this->pageRules(),
        ];
    }

    /**
     * The checks the rules cannot state: the last day is not before the first, and a preset is not sent
     * beside a day.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [...$this->presetCheck(), 'until' => function (Validator $validator): void {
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
     * What the list is kept to, a preset's days resolved now.
     *
     * @param  DayRanges  $ranges  Resolves a preset.
     */
    public function filter(DayRanges $ranges): ShadowChargeFilter
    {
        [$from, $until] = $this->rangeDays($ranges);
        $named = $this->validated('differences');
        $named = is_string($named) ? explode(',', $named) : [];
        $personId = $this->validated('personId');

        return new ShadowChargeFilter(
            $from,
            $until,
            array_values(array_filter(ShadowChargeDifference::cases(), static fn (ShadowChargeDifference $difference): bool => in_array($difference->value, $named, true))),
            is_string($personId) ? $personId : null,
        );
    }
}
