<?php

declare(strict_types=1);

namespace App\Http\Requests\BillingSwitch;

use App\Enums\Memberships\MembershipBiller;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Rule;

/**
 * The input of switching a storage holding's biller (MIG-28): this system, from the day
 * after the last day the store is paid through now. A holding is switched one way only; whether it can be
 * is the operation's to answer, and the input is well formed either way.
 */
#[Example(['billedBy' => 'here', 'paidThrough' => '2030-06-14'])]
#[Describes('Who bills the holding from its next due day: this system (`here`), the one value taken.', field: 'billedBy')]
#[Describes('The last day the store is paid through now, in the organization\'s days: on or after the day it was counted as paid through, its grace not passed, and no more than one term of its price after today. This system bills it from the day after.', field: 'paidThrough')]
final class SwitchRecurringItemBillerRequest extends ApiRequest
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
            'billedBy' => ['required', Rule::in([MembershipBiller::Here->value])],
            'paidThrough' => ['required', 'string', PlanFields::DAY_FORMAT],
        ];
    }

    /** Who bills it from its next due day: always this system. */
    public function billedBy(): MembershipBiller
    {
        return MembershipBiller::from((string) $this->validated('billedBy'));
    }

    /** The last day the store is paid through now, `Y-m-d`. */
    public function paidThrough(): string
    {
        return (string) $this->validated('paidThrough');
    }
}
