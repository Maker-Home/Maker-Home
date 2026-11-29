<?php

declare(strict_types=1);

namespace App\Http\Requests\Recovery;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\DayRange;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of a case's place in the list of cases of failed payments across people (docs/design.md ADM-1,
 * PAY-35): the list's own filters, each optional, as {@see RecoveryCaseListFields} reads them for the list,
 * and no page.
 */
#[Describes(ListRecoveryCasesRequest::STANDING_DESCRIPTION, field: 'standing')]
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
final class ReadRecoveryCaseNeighborsRequest extends ApiRequest
{
    use RecoveryCaseListFields;

    /**
     * The list's filters.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->listRules();
    }
}
