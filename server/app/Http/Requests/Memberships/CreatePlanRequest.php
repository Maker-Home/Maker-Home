<?php

declare(strict_types=1);

namespace App\Http\Requests\Memberships;

use App\Enums\Memberships\PlanTerm;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Hours\HoursFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewPlan;
use App\Support\Refusal;
use Illuminate\Validation\Rule;

/**
 * The input of making a plan (MEM-3, ACC-16): its name, its price for one term, its term,
 * how many people it covers, its grace period in seconds, whether it needs approval and whether the public
 * can buy it, each required, and a description, the areas it grants, its hours and the program its first
 * term starts after (MEM-24), which may be left out.
 * Numbers and flags are taken only as JSON numbers and booleans.
 */
#[NamedInput('price', 'moneyInput')]
#[Describes('A count of minor units.', field: 'price.amount')]
#[Describes('An ISO 4217 currency code.', field: 'price.currency')]
#[Describes('What the plan is and who it is for, as plain text that the join pages show with its line breaks; null, or left out, for none.', field: 'description')]
#[Example(['name' => 'Plan A', 'description' => 'One adult, every day the space is open.', 'price' => ['amount' => 2500, 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => 1, 'gracePeriodSeconds' => 1209600, 'needsApproval' => false, 'publicCanBuy' => true])]
#[Describes(PlanFields::AREAS_WORDS.' Left out, none.', field: 'areaIds')]
#[Describes(PlanFields::AREA_ID_WORDS, field: 'areaIds.*')]
#[Describes(PlanFields::FIRST_TERM_PROGRAM_WORDS.' Left out, none.', field: 'firstTermStartsAfterProgramId')]
#[Describes(HoursFields::WORDS.' Left out, none.', field: 'hours')]
#[Describes(HoursFields::DAY_WORDS, field: 'hours.*.dayOfWeek')]
#[Describes(HoursFields::OPENS_WORDS, field: 'hours.*.opens')]
#[Describes(HoursFields::CLOSES_WORDS, field: 'hours.*.closes')]
#[NamedInput('hours.*', 'hoursPeriodInput')]
#[Describes('What the plan is called.', field: 'name')]
#[Describes('The amount of one term, in the organization\'s currency.', field: 'price')]
#[Describes('How many people the plan covers.', field: 'peopleCovered')]
#[Describes('How long past the paid-through day a membership on the plan is in grace, in seconds.', field: 'gracePeriodSeconds')]
#[Describes('Whether an admin approves a membership on the plan before it starts.', field: 'needsApproval')]
#[Describes('Whether the public can buy it; where false, only admins assign it.', field: 'publicCanBuy')]
final class CreatePlanRequest extends ApiRequest
{
    /**
     * The fields, every one required but the description.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:100'],
            'price' => ['required', 'array'],
            'price.amount' => ['required', 'integer:strict', 'max:'.Money::LARGEST],
            'price.currency' => ['required', 'string', PlanFields::CURRENCY_PATTERN],
            'term' => ['required', Rule::enum(PlanTerm::class)],
            'peopleCovered' => ['required', 'integer:strict', 'min:1', 'max:'.PlanFields::MOST_PEOPLE_COVERED],
            'gracePeriodSeconds' => ['required', 'integer:strict', 'min:0'],
            'needsApproval' => ['required', 'boolean:strict'],
            'publicCanBuy' => ['required', 'boolean:strict'],
            'description' => ['sometimes', 'nullable', 'string', 'max:'.PlanFields::DESCRIPTION_MAX, PlanFields::DESCRIPTION_PATTERN],
            ...PlanFields::areaRules(true),
            ...PlanFields::firstTermProgramRules(),
            ...HoursFields::rules(true),
        ];
    }

    /**
     * The plan to make.
     *
     * @return NewPlan|Refusal The plan, or a refusal with code `invalidArgument` from {@see HoursFields::hours()}.
     */
    public function plan(): NewPlan|Refusal
    {
        $hours = HoursFields::hours($this);
        if ($hours instanceof Refusal) {
            return $hours;
        }

        return new NewPlan(
            name: (string) $this->validated('name'),
            price: new Money((int) $this->validated('price.amount'), (string) $this->validated('price.currency')),
            term: PlanTerm::from((string) $this->validated('term')),
            peopleCovered: (int) $this->validated('peopleCovered'),
            gracePeriodSeconds: (int) $this->validated('gracePeriodSeconds'),
            needsApproval: $this->validated('needsApproval') === true,
            publicCanBuy: $this->validated('publicCanBuy') === true,
            description: $this->description(),
            areaIds: PlanFields::areaIds($this) ?? [],
            hours: $hours,
            firstTermProgramId: PlanFields::firstTermProgramId($this),
        );
    }

    /**
     * The description sent; null for none, or where it is not sent.
     */
    private function description(): ?string
    {
        $description = $this->validated('description');

        return is_string($description) ? $description : null;
    }
}
