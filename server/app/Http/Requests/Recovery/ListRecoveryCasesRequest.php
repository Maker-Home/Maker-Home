<?php

declare(strict_types=1);

namespace App\Http\Requests\Recovery;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Recovery\RecoveryCaseStanding;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\DayRangeFields;
use App\Http\Requests\Ledger\LedgerFields;
use App\Http\Requests\PagedRequest;
use App\Services\Lists\DayRanges;
use App\Support\Contract\DayRange;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;
use App\Support\Recovery\RecoveryCaseFilter;
use Illuminate\Validation\Validator;

/**
 * The input of listing the cases of failed payments across people (docs/design.md PAY-35): what the list is
 * kept to, each if wanted, and the page.
 */
#[Describes(self::STANDING_DESCRIPTION, field: 'standing')]
#[Describes('Only cases for things of one of these types, by their values with a comma between, as `membershipTerm,itemTerm`. Left out for every type.', field: 'type')]
#[Describes('Only cases whose first line was due on this day or later, in the organization\'s time zone.', field: 'from')]
#[Describes('Only cases whose first line was due on this day or earlier, in the organization\'s time zone.', field: 'until')]
#[Describes(DayRange::DESCRIPTION, field: 'datePreset', checkedBeyondRules: true)]
#[Describes('Only cases on which a personal contact with the payer was logged, or, with false, on which none was.', field: 'contacted')]
#[Describes('Only cases an admin\'s hold is in force on today, or, with false, on which none is.', field: 'held')]
#[Filter('standing')]
#[Filter('type')]
#[Filter('from', reads: 'dueOn')]
#[Filter('until', reads: 'dueOn')]
#[Filter('datePreset', reads: 'dueOn')]
#[Filter('contacted', reads: 'lastContactAt')]
#[Filter('held')]
#[DayRange(from: 'from', to: 'until', preset: 'datePreset', moments: false)]
final class ListRecoveryCasesRequest extends ApiRequest
{
    use DayRangeFields;
    use PagedRequest;

    /** What the field `standing` asks, which a person's list of cases takes too. */
    public const string STANDING_DESCRIPTION = 'Only cases that stand in one of these ways now, by their values with a comma between, as `withAdmins,waitingOnMember`. Left out for every case.';

    /**
     * The filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        $type = '(?:'.implode('|', array_map(static fn (InvoiceLineType $type): string => $type->value, InvoiceLineType::cases())).')';

        return [
            'standing' => self::standingRules(),
            'type' => ['sometimes', 'string', 'max:256', 'regex:/^'.$type.'(?:,'.$type.')*$/'],
            'from' => ['sometimes', 'string', LedgerFields::DAY_FORMAT],
            'until' => ['sometimes', 'string', LedgerFields::DAY_FORMAT],
            ...$this->presetRules(),
            'contacted' => ['sometimes', new QueryBoolean],
            'held' => ['sometimes', new QueryBoolean],
            ...$this->pageRules(),
        ];
    }

    /**
     * The rules of the field `standing`, which a person's list of cases takes too: the standings by their
     * values with a comma between.
     *
     * @return list<string>
     */
    public static function standingRules(): array
    {
        $standing = '(?:'.implode('|', array_map(static fn (RecoveryCaseStanding $standing): string => $standing->value, RecoveryCaseStanding::cases())).')';

        return ['sometimes', 'string', 'max:128', 'regex:/^'.$standing.'(?:,'.$standing.')*$/'];
    }

    /**
     * The check the rules cannot state: a preset is not sent beside a day.
     *
     * @return array<string, \Closure(Validator): void> The check, by the field it can fail.
     */
    public function after(): array
    {
        return $this->presetCheck();
    }

    /**
     * What the list is kept to, a preset's days resolved now.
     *
     * @param  DayRanges  $ranges  Resolves a preset.
     */
    public function filter(DayRanges $ranges): RecoveryCaseFilter
    {
        [$from, $until] = $this->rangeDays($ranges);

        return new RecoveryCaseFilter(
            $this->named('standing', RecoveryCaseStanding::cases()),
            $this->named('type', InvoiceLineType::cases()),
            $from,
            $until,
            $this->yesOrNo('contacted'),
            $this->yesOrNo('held'),
        );
    }

    /**
     * The values of an enum a field names with a comma between, each once, in the enum's order; none where
     * the field is left out.
     *
     * @template T of \BackedEnum
     *
     * @param  string  $field  The field.
     * @param  list<T>  $cases  The enum's cases.
     * @return list<T>
     */
    private function named(string $field, array $cases): array
    {
        $value = $this->validated($field);
        if (! is_string($value)) {
            return [];
        }
        $named = explode(',', $value);

        return array_values(array_filter($cases, static fn (\BackedEnum $case): bool => in_array((string) $case->value, $named, true)));
    }

    /**
     * A yes or no the query gave; null where it was left out.
     *
     * @param  string  $field  The field.
     */
    private function yesOrNo(string $field): ?bool
    {
        $value = $this->validated($field);

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }
}
