<?php

declare(strict_types=1);

namespace App\Http\Requests\Memberships;

use App\Enums\Memberships\PlanTerm;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Hours\HoursFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\NamedInput;
use App\Support\Memberships\Money;
use App\Support\Memberships\PlanChange;
use App\Support\Refusal;
use Illuminate\Validation\Rule;

/**
 * The input of changing a plan, its price included (MEM-3, ACC-16): only the fields
 * sent are changed, and a change that sends none is refused. A price sent is a whole price, amount and
 * currency; the areas the plan grants and its hours, each sent whole; the program its first term starts
 * after, or none (MEM-24).
 */
#[Example(['name' => 'Individual', 'term' => 'monthly', 'peopleCovered' => 1, 'gracePeriodSeconds' => 604800, 'needsApproval' => false, 'publicCanBuy' => true, 'description' => 'Round-the-clock access to every shop for one member.', 'areaIds' => [], 'firstTermStartsAfterProgramId' => 'Jx4pS9mC'])]
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed.')]
#[NamedInput('price', 'moneyInput')]
#[Describes('A count of minor units.', field: 'price.amount')]
#[Describes('An ISO 4217 currency code.', field: 'price.currency')]
#[Describes('What the plan is and who it is for, as plain text that the join pages show with its line breaks; null for none.', field: 'description')]
#[Describes(PlanFields::AREAS_WORDS.' Left out, they are unchanged.', field: 'areaIds')]
#[Describes(PlanFields::AREA_ID_WORDS, field: 'areaIds.*')]
#[Describes(PlanFields::FIRST_TERM_PROGRAM_WORDS.' Left out, it is unchanged; a change judges only what it sends.', field: 'firstTermStartsAfterProgramId')]
#[Describes(HoursFields::WORDS.' Left out, they are unchanged.', field: 'hours')]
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
final class ChangePlanRequest extends ApiRequest
{
    /**
     * The fields, each optional.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'min:1', 'max:100'],
            'price' => ['sometimes', 'array', 'min:1'],
            'price.amount' => ['required_with:price', 'integer:strict', 'max:'.Money::LARGEST],
            'price.currency' => ['required_with:price', 'string', PlanFields::CURRENCY_PATTERN],
            'term' => ['sometimes', Rule::enum(PlanTerm::class)],
            'peopleCovered' => ['sometimes', 'integer:strict', 'min:1', 'max:'.PlanFields::MOST_PEOPLE_COVERED],
            'gracePeriodSeconds' => ['sometimes', 'integer:strict', 'min:0'],
            'needsApproval' => ['sometimes', 'boolean:strict'],
            'publicCanBuy' => ['sometimes', 'boolean:strict'],
            'description' => ['sometimes', 'nullable', 'string', 'max:'.PlanFields::DESCRIPTION_MAX, PlanFields::DESCRIPTION_PATTERN],
            ...PlanFields::areaRules(true),
            ...PlanFields::firstTermProgramRules(),
            ...HoursFields::rules(true),
        ];
    }

    /**
     * The change asked for.
     *
     * @return PlanChange|Refusal The change, or a refusal with code `invalidArgument` from {@see HoursFields::hours()}.
     */
    public function change(): PlanChange|Refusal
    {
        $hours = HoursFields::hours($this);
        if ($hours instanceof Refusal) {
            return $hours;
        }
        $term = $this->validated('term');
        $people = $this->validated('peopleCovered');
        $grace = $this->validated('gracePeriodSeconds');
        $needsApproval = $this->validated('needsApproval');
        $publicCanBuy = $this->validated('publicCanBuy');
        $name = $this->validated('name');

        return new PlanChange(
            name: is_string($name) ? $name : null,
            price: $this->has('price') ? new Money((int) $this->validated('price.amount'), (string) $this->validated('price.currency')) : null,
            term: is_string($term) ? PlanTerm::from($term) : null,
            peopleCovered: is_int($people) ? $people : null,
            gracePeriodSeconds: is_int($grace) ? $grace : null,
            needsApproval: is_bool($needsApproval) ? $needsApproval : null,
            publicCanBuy: is_bool($publicCanBuy) ? $publicCanBuy : null,
            changesDescription: array_key_exists('description', $this->validated()),
            description: $this->description(),
            areaIds: PlanFields::areaIds($this),
            hours: $hours,
            changesFirstTermProgram: PlanFields::sendsFirstTermProgram($this),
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
