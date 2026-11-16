<?php

declare(strict_types=1);

namespace App\Http\Requests\Memberships;

use App\Enums\Memberships\PlanTerm;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\NamedInput;
use App\Support\Memberships\Money;
use App\Support\Memberships\PlanChange;
use Illuminate\Validation\Rule;

/**
 * The input of changing a plan, its price included (docs/design.md MEM-3, D175): only the fields sent
 * are changed, and a change that sends none is refused. A price sent is a whole price, amount and
 * currency.
 */
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed.')]
#[NamedInput('price', 'moneyInput')]
#[Describes('A count of minor units.', field: 'price.amount')]
#[Describes('An ISO 4217 currency code.', field: 'price.currency')]
#[Describes('What the plan is and who it is for, as plain text that the join pages show with its line breaks; null for none.', field: 'description')]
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
            'price.amount' => ['required_with:price', 'integer:strict'],
            'price.currency' => ['required_with:price', 'string', PlanFields::CURRENCY_PATTERN],
            'term' => ['sometimes', Rule::enum(PlanTerm::class)],
            'peopleCovered' => ['sometimes', 'integer:strict', 'min:1', 'max:'.PlanFields::MOST_PEOPLE_COVERED],
            'gracePeriodSeconds' => ['sometimes', 'integer:strict', 'min:0'],
            'needsApproval' => ['sometimes', 'boolean:strict'],
            'publicCanBuy' => ['sometimes', 'boolean:strict'],
            'description' => ['sometimes', 'nullable', 'string', 'max:'.PlanFields::DESCRIPTION_MAX, PlanFields::DESCRIPTION_PATTERN],
        ];
    }

    /**
     * The change asked for.
     */
    public function change(): PlanChange
    {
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
