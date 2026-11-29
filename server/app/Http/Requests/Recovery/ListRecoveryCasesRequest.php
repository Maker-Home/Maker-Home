<?php

declare(strict_types=1);

namespace App\Http\Requests\Recovery;

use App\Enums\Recovery\RecoveryCaseStanding;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\DayRange;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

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
    use PagedRequest;
    use RecoveryCaseListFields;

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
        return [
            ...$this->listRules(),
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
}
