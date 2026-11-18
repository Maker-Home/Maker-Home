<?php

declare(strict_types=1);

namespace App\Http\Requests\Memberships;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of a membership's place in a list of memberships (docs/design.md ADM-1, R526): the list's own
 * plan, standing, household and order, each optional, as {@see MembershipListFields} reads them, and no page.
 */
#[Describes('Only memberships on this plan.', field: 'planId')]
#[Describes('Only memberships of this standing.', field: 'standing')]
#[Describes('Only memberships of this household.', field: 'householdId')]
#[Describes('The field to sort on. A leading minus sorts from last to first.', field: 'sort')]
#[Filter('planId', reads: 'plan')]
#[Filter('standing')]
#[Filter('householdId')]
final class ReadMembershipNeighborsRequest extends ApiRequest
{
    use MembershipListFields;

    /**
     * The list's filters and order.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->listRules();
    }
}
