<?php

declare(strict_types=1);

namespace App\Http\Requests\Memberships;

use App\Enums\Memberships\MembershipSort;
use App\Enums\Memberships\Standing;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Memberships\MembershipFilter;
use Illuminate\Validation\Rule;

/**
 * The input of listing memberships (docs/design.md ADM-1, API-5): the plan, the standing and the
 * household to keep to, each optional, the order, and the page.
 */
#[Describes('Only memberships on this plan.', field: 'planId')]
#[Describes('Only memberships of this standing.', field: 'standing')]
#[Describes('Only memberships of this household.', field: 'householdId')]
#[Describes('The field to sort on. A leading minus sorts from last to first.', field: 'sort')]
final class ListMembershipsRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filters, the order, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'planId' => ['sometimes', 'string', PlanFields::ID_PATTERN],
            'standing' => ['sometimes', Rule::enum(Standing::class)],
            'householdId' => ['sometimes', 'string', PlanFields::ID_PATTERN],
            'sort' => ['sometimes', Rule::enum(MembershipSort::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * The memberships asked for.
     */
    public function filter(): MembershipFilter
    {
        $planId = $this->validated('planId');
        $standing = $this->validated('standing');
        $householdId = $this->validated('householdId');
        $sort = $this->validated('sort');

        return new MembershipFilter(
            planId: is_string($planId) ? $planId : null,
            standing: is_string($standing) ? Standing::from($standing) : null,
            householdId: is_string($householdId) ? $householdId : null,
            sort: is_string($sort) ? MembershipSort::from($sort) : null,
        );
    }
}
