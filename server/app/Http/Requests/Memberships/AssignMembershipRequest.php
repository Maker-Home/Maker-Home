<?php

declare(strict_types=1);

namespace App\Http\Requests\Memberships;

use App\Enums\Memberships\AssignmentKind;
use App\Http\Requests\ApiRequest;
use App\Services\Memberships\MembershipDays;
use App\Support\Contract\Describes;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of assigning a membership without charge (docs/design.md MEM-11): the person, the plan, the
 * kind, the reason, and an end date where there is one, which is today or later. Whether the person and
 * the plan exist is the operation's to answer, with `unknownReference`; the input is well formed either
 * way.
 */
#[Describes('The last day it runs, where it has one: today or later, in the organization\'s days.', field: 'endsOn', checkedBeyondRules: true)]
final class AssignMembershipRequest extends ApiRequest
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
            'personId' => ['required', 'string', PlanFields::ID_PATTERN],
            'planId' => ['required', 'string', PlanFields::ID_PATTERN],
            'kind' => ['required', Rule::enum(AssignmentKind::class)],
            'reason' => ['required', 'string', 'min:1', 'max:2000'],
            'endsOn' => ['sometimes', 'nullable', 'string', PlanFields::DAY_FORMAT],
        ];
    }

    /**
     * The check the rules cannot state: an end is today or later.
     *
     * @param  MembershipDays  $days  Today, in the organization's days.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(MembershipDays $days): array
    {
        return ['endsOn' => function (Validator $validator) use ($days): void {
            $endsOn = $this->input('endsOn');
            if ($validator->errors()->isEmpty() && is_string($endsOn) && $endsOn < $days->today()) {
                $validator->errors()->add('endsOn', 'A membership ends today or later.');
            }
        }];
    }

    /**
     * The public id of the person given it.
     */
    public function personId(): string
    {
        return (string) $this->validated('personId');
    }

    /**
     * The public id of the plan.
     */
    public function planId(): string
    {
        return (string) $this->validated('planId');
    }

    /**
     * The kind.
     */
    public function kind(): AssignmentKind
    {
        return AssignmentKind::from((string) $this->validated('kind'));
    }

    /**
     * Why, as the admin wrote it.
     */
    public function reason(): string
    {
        return (string) $this->validated('reason');
    }

    /**
     * The last day it runs, `Y-m-d`; null for no end.
     */
    public function endsOn(): ?string
    {
        $endsOn = $this->validated('endsOn');

        return is_string($endsOn) ? $endsOn : null;
    }
}
