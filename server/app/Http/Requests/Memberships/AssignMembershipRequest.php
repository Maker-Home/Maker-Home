<?php

declare(strict_types=1);

namespace App\Http\Requests\Memberships;

use App\Http\Requests\ApiRequest;
use App\Services\Memberships\MembershipDays;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\JudgedAsPath;
use Illuminate\Validation\Validator;

/**
 * The input of assigning a membership (MEM-11): the person, the plan, and whether it
 * is sponsored, without charge, or to be paid. A sponsored one takes a reason and, where it has one, an
 * end date, which is today or later; one to be paid takes neither. Whether the person and the plan exist
 * is the operation's to answer, with `unknownReference`; the input is well formed either way.
 */
#[Example(['personId' => 'Lt4wQ9zN', 'planId' => 'Pm3xR7cV', 'withoutCharge' => true, 'reason' => 'Volunteer coordinator for the open house.', 'endsOn' => '2030-12-31'])]
#[Describes('The person given it.', field: 'personId')]
#[Describes('The plan, any plan, one the public cannot buy included.', field: 'planId')]
#[Describes('True for a sponsored membership: without charge, started today, never invoiced and not renewed. False for one to be paid: pending, with an invoice for its first term from today raised to whoever pays for the person, and nothing charged.', field: 'withoutCharge')]
#[Describes('Why it is sponsored, as the admin writes it; only admins read it. Given exactly when withoutCharge is true.', field: 'reason', checkedBeyondRules: true)]
#[Describes('The last day a sponsored membership runs, where it has one: today or later, in the organization\'s days. Given only when withoutCharge is true.', field: 'endsOn', checkedBeyondRules: true)]
#[JudgedAsPath('personId', aboutPerson: true)]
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
            'withoutCharge' => ['required', 'boolean:strict'],
            'reason' => ['sometimes', 'string', 'min:1', 'max:2000'],
            'endsOn' => ['sometimes', 'nullable', 'string', PlanFields::DAY_FORMAT],
        ];
    }

    /**
     * The checks the rules cannot state: a reason is given exactly when the membership is sponsored, an end
     * only then, and an end is today or later.
     *
     * @param  MembershipDays  $days  Today, in the organization's days.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(MembershipDays $days): array
    {
        return [
            'reason' => function (Validator $validator): void {
                $free = $this->input('withoutCharge');
                if (is_bool($free) && $free !== $this->has('reason')) {
                    $validator->errors()->add('reason', $free ? 'A sponsored membership says why.' : 'Only a sponsored membership takes a reason.');
                }
            },
            'endsOn' => function (Validator $validator) use ($days): void {
                $endsOn = $this->input('endsOn');
                if ($this->input('withoutCharge') === false && $this->has('endsOn')) {
                    $validator->errors()->add('endsOn', 'Only a sponsored membership takes an end date. One to be paid renews until it is ended.');
                } elseif ($validator->errors()->isEmpty() && is_string($endsOn) && ! $days->mayEndOn($endsOn)) {
                    $validator->errors()->add('endsOn', MembershipDays::ENDS_TOO_EARLY);
                }
            },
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
     * Whether it is sponsored, without charge; false for one to be paid.
     */
    public function withoutCharge(): bool
    {
        return $this->validated('withoutCharge') === true;
    }

    /**
     * Why it is sponsored, as the admin wrote it; null for one to be paid.
     */
    public function reason(): ?string
    {
        $reason = $this->validated('reason');

        return is_string($reason) ? $reason : null;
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
