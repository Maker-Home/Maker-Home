<?php

declare(strict_types=1);

namespace App\Http\Requests\Recovery;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Recovery\RecoveryCaseStanding;
use App\Http\Requests\DayRangeFields;
use App\Http\Requests\Ledger\LedgerFields;
use App\Services\Lists\DayRanges;
use App\Support\Contract\QueryBoolean;
use App\Support\Recovery\RecoveryCaseFilter;
use Illuminate\Validation\Validator;

/**
 * The fields that say which cases the list of cases across people keeps (docs/design.md ADM-1, PAY-35):
 * the standings, the types, the days the first line was due or a preset of them, whether a contact was
 * logged and whether a hold is in force, each optional, as the list and a case's place in it both read them.
 */
trait RecoveryCaseListFields
{
    use DayRangeFields;

    /**
     * The rules of the filters.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        $type = '(?:'.implode('|', array_map(static fn (InvoiceLineType $type): string => $type->value, InvoiceLineType::cases())).')';

        return [
            'standing' => ListRecoveryCasesRequest::standingRules(),
            'type' => ['sometimes', 'string', 'max:256', 'regex:/^'.$type.'(?:,'.$type.')*$/'],
            'from' => ['sometimes', 'string', LedgerFields::DAY_FORMAT],
            'until' => ['sometimes', 'string', LedgerFields::DAY_FORMAT],
            ...$this->presetRules(),
            'contacted' => ['sometimes', new QueryBoolean],
            'held' => ['sometimes', new QueryBoolean],
        ];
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
