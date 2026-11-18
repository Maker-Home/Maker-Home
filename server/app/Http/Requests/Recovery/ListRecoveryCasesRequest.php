<?php

declare(strict_types=1);

namespace App\Http\Requests\Recovery;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Recovery\RecoveryCaseStanding;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;
use App\Support\Recovery\RecoveryCaseFilter;

/**
 * The input of listing the cases of failed payments across people (docs/design.md PAY-35): what the list is
 * kept to, each if wanted, and the page.
 */
#[Describes('Only cases that stand in one of these ways now, by their values with a comma between, as `withAdmins,waitingOnMember`. Left out for every case.', field: 'standing')]
#[Describes('Only cases for things of one of these types, by their values with a comma between, as `membershipTerm,itemTerm`. Left out for every type.', field: 'type')]
#[Describes('Only cases whose first line was due on this day or later, in the organization\'s time zone.', field: 'from')]
#[Describes('Only cases whose first line was due on this day or earlier, in the organization\'s time zone.', field: 'until')]
#[Describes('Only cases on which a personal contact with the payer was logged, or, with false, on which none was.', field: 'contacted')]
#[Describes('Only cases an admin\'s hold is in force on today, or, with false, on which none is.', field: 'held')]
#[Filter('standing')]
#[Filter('type')]
#[Filter('from', reads: 'dueOn')]
#[Filter('until', reads: 'dueOn')]
#[Filter('contacted', reads: 'lastContactAt')]
#[Filter('held')]
final class ListRecoveryCasesRequest extends ApiRequest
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
        $standing = '(?:'.implode('|', array_map(static fn (RecoveryCaseStanding $standing): string => $standing->value, RecoveryCaseStanding::cases())).')';
        $type = '(?:'.implode('|', array_map(static fn (InvoiceLineType $type): string => $type->value, InvoiceLineType::cases())).')';

        return [
            'standing' => ['sometimes', 'string', 'max:128', 'regex:/^'.$standing.'(?:,'.$standing.')*$/'],
            'type' => ['sometimes', 'string', 'max:256', 'regex:/^'.$type.'(?:,'.$type.')*$/'],
            'from' => ['sometimes', 'string', LedgerFields::DAY_FORMAT],
            'until' => ['sometimes', 'string', LedgerFields::DAY_FORMAT],
            'contacted' => ['sometimes', new QueryBoolean],
            'held' => ['sometimes', new QueryBoolean],
            ...$this->pageRules(),
        ];
    }

    /**
     * What the list is kept to.
     */
    public function filter(): RecoveryCaseFilter
    {
        $from = $this->validated('from');
        $until = $this->validated('until');

        return new RecoveryCaseFilter(
            $this->named('standing', RecoveryCaseStanding::cases()),
            $this->named('type', InvoiceLineType::cases()),
            is_string($from) ? $from : null,
            is_string($until) ? $until : null,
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
