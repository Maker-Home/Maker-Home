<?php

declare(strict_types=1);

namespace App\Http\Requests\Memberships;

use App\Enums\Memberships\MembershipSort;
use App\Enums\Memberships\Standing;
use App\Support\Memberships\MembershipFilter;
use Illuminate\Validation\Rule;

/**
 * The fields that say which memberships a list of them keeps and in what order (docs/design.md ADM-1,
 * API-5): the plan, the standing and the household to keep to, each optional, and the order, as a list of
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
            'standing' => ['sometimes', Rule::enum(Standing::class)],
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
