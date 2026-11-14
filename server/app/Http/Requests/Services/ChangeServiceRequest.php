<?php

declare(strict_types=1);

namespace App\Http\Requests\Services;

use App\Enums\Services\ServiceTakenBy;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\MinimumFields;
use App\Support\Services\ServiceChange;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of changing an extra service (docs/design.md SVC-1, SVC-3, PAY-67): only the fields sent are
 * changed, and a change that sends none is refused. The terms sent are the terms it is offered on from
 * then, whole. Whether it hands out numbered units is never changed.
 */
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed. Whether a service hands out numbered units is never changed.')]
#[Describes('What the service is called; a service always has a name.', field: 'name', checkedBeyondRules: true)]
#[Describes('The terms it is offered on from now, at most one of each length, the price of each as given. A length left out is taken off, and kept as not offered.', field: 'terms', checkedBeyondRules: true)]
#[Describes('The length of the term.', field: 'terms.*.term')]
#[Describes('The price of one term of that length, a count of minor units, nothing or more.', field: 'terms.*.price.amount')]
#[Describes('An ISO 4217 currency code: the organization\'s own, or the change is refused with currencyRefused.', field: 'terms.*.price.currency')]
#[Describes('Who may take it.', field: 'takenBy')]
#[Describes('How long past the last paid day a holding of it is in grace, in seconds.', field: 'gracePeriodSeconds')]
#[Describes('The key of the tax class its lines are set apart in; null puts them back in the class of the kind of line serviceTerm.', field: 'taxClassKey')]
#[Describes('Whether it may be taken now. A holding of it already made is not ended by this.', field: 'offered')]
final class ChangeServiceRequest extends ApiRequest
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
            'name' => ['sometimes', 'string', 'min:1', 'max:'.ServiceFields::NAME_LENGTH],
            ...ServiceFields::termRules(false),
            'takenBy' => ['sometimes', Rule::enum(ServiceTakenBy::class)],
            'gracePeriodSeconds' => ['sometimes', 'integer:strict', 'min:0', 'max:'.ServiceFields::MOST_GRACE_SECONDS],
            'taxClassKey' => ['sometimes', 'nullable', 'string', ServiceFields::TAX_CLASS_KEY_PATTERN],
            'offered' => ['sometimes', 'boolean:strict'],
        ];
    }

    /**
     * The checks the rules cannot state: a name sent is not empty, and no length is given twice.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            'name' => ServiceFields::notEmpty($this->input('name') === '', 'name', 'A service has a name.'),
            'terms' => ServiceFields::termsOnceEach($this->input('terms')),
        ];
    }

    /**
     * The change asked for.
     */
    public function change(): ServiceChange
    {
        $name = $this->validated('name');
        $takenBy = $this->validated('takenBy');
        $grace = $this->validated('gracePeriodSeconds');
        $offered = $this->validated('offered');
        $key = $this->validated('taxClassKey');

        return new ServiceChange(
            name: is_string($name) ? $name : null,
            terms: $this->has('terms') ? ServiceFields::terms((array) $this->validated('terms')) : null,
            takenBy: is_string($takenBy) ? ServiceTakenBy::from($takenBy) : null,
            gracePeriodSeconds: is_int($grace) ? $grace : null,
            setsTaxClass: array_key_exists('taxClassKey', $this->validated()),
            taxClassKey: is_string($key) ? $key : null,
            offered: is_bool($offered) ? $offered : null,
        );
    }
}
