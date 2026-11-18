<?php

declare(strict_types=1);

namespace App\Http\Requests\Billing;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

#[Describes('The first day whose renewals are listed, `Y-m-d` in the organization\'s time zone.', field: 'from')]
#[Describes('The last day whose renewals are listed, `Y-m-d`: on or after the first, and at most 92 days on from it.', field: 'until', checkedBeyondRules: true)]
#[Filter('from', reads: 'dueOn')]
#[Filter('until', reads: 'dueOn')]
final class ListUpcomingRenewalsRequest extends ApiRequest
{
    use BillingDayBounds;

    /**
     * The two days.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->dayRules();
    }
}
