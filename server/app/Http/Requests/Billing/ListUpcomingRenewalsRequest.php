<?php

declare(strict_types=1);

namespace App\Http\Requests\Billing;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\DayRange;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

#[Describes('The first day whose renewals are listed, `Y-m-d` in the organization\'s time zone. Needed unless datePreset is sent.', field: 'from')]
#[Describes('The last day whose renewals are listed, `Y-m-d`: on or after the first, and at most 92 days on from it. Needed unless datePreset is sent.', field: 'until', checkedBeyondRules: true)]
#[Describes(DayRange::DESCRIPTION, field: 'datePreset', checkedBeyondRules: true)]
#[Filter('from', reads: 'dueOn')]
#[Filter('until', reads: 'dueOn')]
#[Filter('datePreset', reads: 'dueOn')]
#[DayRange(from: 'from', to: 'until', preset: 'datePreset', moments: false)]
final class ListUpcomingRenewalsRequest extends ApiRequest
{
    use BillingDayBounds;
    use PagedRequest;

    /**
     * The two days and the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [...$this->dayRules(), ...$this->pageRules()];
    }
}
