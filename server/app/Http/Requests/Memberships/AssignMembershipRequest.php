<?php

declare(strict_types=1);

namespace App\Http\Requests\Memberships;

use App\Enums\Memberships\AssignmentKind;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use Illuminate\Validation\Rule;

/**
 * The input of assigning a membership without charge (docs/design.md MEM-11): the person, the plan, the
 * kind, the reason, and an end date where there is one. Whether the person and the plan exist is the
 * operation's to answer, with `unknownReference`; the input is well formed either way.
 */
#[Describes('An end date, where there is one.', field: 'endsOn')]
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
