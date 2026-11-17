<?php

declare(strict_types=1);

namespace App\Http\Requests\Memberships;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;

/**
 * The input of changing a membership's plan (docs/design.md MEM-7, PAY-40, PAY-41, PAY-44): the plan it moves
 * to, and the day the change takes effect as the preview gave it, so a change is made only as it was shown.
 * Whether the caller may choose that plan, and whether that day is still the day it takes effect, are the
 * operation's to answer.
 */
#[Describes('The plan to move to: one sold online, or any plan for a caller who may assign memberships.', field: 'planId')]
#[Describes('The day the change takes effect, as previewMembershipPlanChange gave it: today for a dearer plan of the same term length, the next billing day for any other. Checked against the clock: a day that is no longer the one the change takes effect on is refused, as malformed, or for a change between monthly and yearly as termLengthChangesOnBillingDay.', field: 'effectiveOn')]
final class ChangeMembershipPlanRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'planId' => ['required', 'string', PlanFields::ID_PATTERN],
            'effectiveOn' => ['required', 'string', PlanFields::DAY_FORMAT],
        ];
    }

    /**
     * The public id of the plan.
     */
    public function planId(): string
    {
        return (string) $this->validated('planId');
    }

    /**
     * The day it takes effect, `Y-m-d`.
     */
    public function effectiveOn(): string
    {
        return (string) $this->validated('effectiveOn');
    }
}
