<?php

declare(strict_types=1);

namespace App\Http\Requests\Memberships;

use App\Enums\Memberships\PlanTerm;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewPlan;
use Illuminate\Validation\Rule;

/**
 * The input of making a plan (docs/design.md MEM-3): its name, its price for one term, its term, how
 * many people it covers, its grace period in seconds, whether it needs approval, whether its
 * memberships may be paused and whether the public can buy it. Numbers and flags are taken only as JSON numbers and booleans.
 */
#[NamedInput('price', 'moneyInput')]
#[Describes('A count of minor units.', field: 'price.amount')]
#[Describes('An ISO 4217 currency code.', field: 'price.currency')]
#[Example(['name' => 'Plan A', 'price' => ['amount' => 2500, 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => 1, 'gracePeriodSeconds' => 1209600, 'needsApproval' => false, 'allowsPause' => true, 'publicCanBuy' => true])]
final class CreatePlanRequest extends ApiRequest
{
    /**
     * The fields, every one required.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:100'],
            'price' => ['required', 'array'],
            'price.amount' => ['required', 'integer:strict'],
            'price.currency' => ['required', 'string', PlanFields::CURRENCY_PATTERN],
            'term' => ['required', Rule::enum(PlanTerm::class)],
            'peopleCovered' => ['required', 'integer:strict', 'min:1', 'max:'.PlanFields::MOST_PEOPLE_COVERED],
            'gracePeriodSeconds' => ['required', 'integer:strict', 'min:0'],
            'needsApproval' => ['required', 'boolean:strict'],
            'allowsPause' => ['required', 'boolean:strict'],
            'publicCanBuy' => ['required', 'boolean:strict'],
        ];
    }

    /**
     * The plan to make.
     */
    public function plan(): NewPlan
    {
        return new NewPlan(
            name: (string) $this->validated('name'),
            price: new Money((int) $this->validated('price.amount'), (string) $this->validated('price.currency')),
            term: PlanTerm::from((string) $this->validated('term')),
            peopleCovered: (int) $this->validated('peopleCovered'),
            gracePeriodSeconds: (int) $this->validated('gracePeriodSeconds'),
            needsApproval: $this->validated('needsApproval') === true,
            allowsPause: $this->validated('allowsPause') === true,
            publicCanBuy: $this->validated('publicCanBuy') === true,
        );
    }
}
