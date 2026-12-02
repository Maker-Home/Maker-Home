<?php

declare(strict_types=1);

namespace App\Http\Requests\MembershipPlanChanges;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of asking what a change of a membership's plan would do (docs/design.md MEM-7, PAY-39): the plan
 * it would move to. Whether the caller may choose that plan is the operation's to answer, with
 * `unknownReference`.
 */
#[Describes('The plan to move to: one sold online, or any plan for a caller who may assign memberships.', field: 'planId')]
#[Example(['planId' => 'Kq7mZx2NvR9tLb4WpY8sHd'])]
final class PreviewMembershipPlanChangeRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['planId' => ['required', 'string', PlanFields::ID_PATTERN]];
    }

    /**
     * The public id of the plan.
     */
    public function planId(): string
    {
        return (string) $this->validated('planId');
    }
}
