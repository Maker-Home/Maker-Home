<?php

declare(strict_types=1);

namespace App\Http\Requests\Memberships;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing memberships (docs/design.md ADM-1, API-5): the plan, the standing and the
 * household to keep to, each optional, the order, and the page, as {@see MembershipListFields} reads them.
 */
#[Describes('Only memberships on this plan.', field: 'planId')]
#[Describes('Only memberships of this standing.', field: 'standing')]
#[Describes('Only memberships of this household.', field: 'householdId')]
#[Describes('The field to sort on. A leading minus sorts from last to first.', field: 'sort')]
#[Filter('planId', reads: 'plan')]
#[Filter('standing')]
#[Filter('householdId')]
final class ListMembershipsRequest extends ApiRequest
{
    use MembershipListFields;
    use PagedRequest;

    /**
     * The filters, the order, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [...$this->listRules(), ...$this->pageRules()];
    }
}
