<?php

declare(strict_types=1);

namespace App\Http\Requests\Memberships;

use App\Enums\Memberships\PlanChangeTimeframe;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use Illuminate\Validation\Rule;

/**
 * The input of changing a membership's plan (docs/design.md MEM-7, PAY-40, PAY-41, PAY-44, D306): the plan it
 * moves to, for a move down how it takes effect, and the day the change takes effect as the preview gave it,
 * so a change is made only as it was shown. Whether the caller may choose that plan, whether the change is a
 * move down that needs `takesEffect`, and whether that day is still the day it takes effect, are the
 * operation's to answer.
 */
#[Describes('The plan to move to: one sold online, or any plan for a caller who may assign memberships.', field: 'planId')]
#[Describes('How a move down takes effect, as the caller who may make one chose: `termEnd` the day after the paid-through day with nothing given back, or `now`. Required for a move down, and refused for any other change, which takes effect at once.', field: 'takesEffect')]
#[Describes('The day the change takes effect, as previewMembershipPlanChange gave it: today for a change made now, the preview\'s atTermEnd for a move down at the end of the paid term. Checked against the clock: a day that is no longer the one the change takes effect on is refused as malformed.', field: 'effectiveOn')]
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
            'takesEffect' => ['sometimes', Rule::enum(PlanChangeTimeframe::class)],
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
     * How a move down takes effect; null where none was sent.
     */
    public function takesEffect(): ?PlanChangeTimeframe
    {
        $way = $this->validated('takesEffect');

        return is_string($way) ? PlanChangeTimeframe::from($way) : null;
    }

    /**
     * The day it takes effect, `Y-m-d`.
     */
    public function effectiveOn(): string
    {
        return (string) $this->validated('effectiveOn');
    }
}
