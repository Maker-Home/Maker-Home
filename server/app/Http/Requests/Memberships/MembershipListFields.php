<?php

declare(strict_types=1);

namespace App\Http\Requests\Memberships;

use App\Enums\Memberships\MembershipSort;
use App\Enums\Memberships\MembershipStatus;
use App\Support\Memberships\MembershipFilter;
use Illuminate\Validation\Rule;

/**
 * The fields that say which memberships a list of them keeps and in what order (docs/design.md ADM-1,
 * API-5): the plan, the status and the household to keep to, each optional, and the order, as a list of
 * memberships and a membership's place in it both read them.
 */
trait MembershipListFields
{
    /**
     * The rules of the filters and the order.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'planId' => ['sometimes', 'string', PlanFields::ID_PATTERN],
            'status' => ['sometimes', Rule::enum(MembershipStatus::class)],
            'householdId' => ['sometimes', 'string', PlanFields::ID_PATTERN],
            'sort' => ['sometimes', Rule::enum(MembershipSort::class)],
        ];
    }

    /**
     * The memberships asked for.
     */
    public function filter(): MembershipFilter
    {
        $planId = $this->validated('planId');
        $status = $this->validated('status');
        $householdId = $this->validated('householdId');
        $sort = $this->validated('sort');

        return new MembershipFilter(
            planId: is_string($planId) ? $planId : null,
            status: is_string($status) ? MembershipStatus::from($status) : null,
            householdId: is_string($householdId) ? $householdId : null,
            sort: is_string($sort) ? MembershipSort::from($sort) : null,
        );
    }
}
