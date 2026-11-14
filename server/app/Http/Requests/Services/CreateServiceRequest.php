<?php

declare(strict_types=1);

namespace App\Http\Requests\Services;

use App\Enums\Services\ServiceTakenBy;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\Services\NewService;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of making an extra service (docs/design.md SVC-1, SVC-3, PAY-67): its name, the terms it is
 * offered on with the price of each, whether it hands out numbered units, who may take it, its grace in
 * seconds, the tax class its lines are set apart in, and whether it is offered. Numbers and flags are
 * taken only as JSON numbers and booleans.
 */
#[Describes('What the service is called.', field: 'name')]
#[Describes('The terms it is offered on, at most one of each length: a small service may be offered by the year alone, or by the month and by the year.', field: 'terms', checkedBeyondRules: true)]
#[Describes('The length of the term.', field: 'terms.*.term')]
#[Describes('The price of one term of that length, a count of minor units, nothing or more.', field: 'terms.*.price.amount')]
#[Describes('An ISO 4217 currency code: the organization\'s own, or the service is refused with currencyRefused.', field: 'terms.*.price.currency')]
#[Describes('Whether it hands out numbered units, such as totes, so that it is limited to them. It never changes once the service is made.', field: 'numbered')]
#[Describes('Who may take it: members in good standing, as most services are, or only a person an admin gives it to.', field: 'takenBy')]
#[Describes('How long past the last paid day a holding of it is in grace, in seconds.', field: 'gracePeriodSeconds')]
#[Describes('The key of the tax class its lines are set apart in, where it differs from the class of the kind of line serviceTerm; left out or null for that class.', field: 'taxClassKey')]
#[Describes('Whether it may be taken once it is made; left out, it may.', field: 'offered')]
#[InputDefault('offered', true)]
#[Example(['name' => 'Storage tote', 'terms' => [['term' => 'yearly', 'price' => ['amount' => 6000, 'currency' => 'USD']]], 'numbered' => true, 'takenBy' => 'membersInGoodStanding', 'gracePeriodSeconds' => 1209600])]
final class CreateServiceRequest extends ApiRequest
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
            'name' => ['required', 'string', 'min:1', 'max:'.ServiceFields::NAME_LENGTH],
            ...ServiceFields::termRules(true),
            'numbered' => ['required', 'boolean:strict'],
            'takenBy' => ['required', Rule::enum(ServiceTakenBy::class)],
            'gracePeriodSeconds' => ['required', 'integer:strict', 'min:0', 'max:'.ServiceFields::MOST_GRACE_SECONDS],
            'taxClassKey' => ['sometimes', 'nullable', 'string', ServiceFields::TAX_CLASS_KEY_PATTERN],
            'offered' => ['sometimes', 'boolean:strict'],
        ];
    }

    /**
     * The checks the rules cannot state: no length is given twice.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return ['terms' => ServiceFields::termsOnceEach($this->input('terms'))];
    }

    /**
     * The service to make.
     */
    public function service(): NewService
    {
        $key = $this->validated('taxClassKey');

        return new NewService(
            name: (string) $this->validated('name'),
            terms: ServiceFields::terms((array) $this->validated('terms')),
            numbered: $this->validated('numbered') === true,
            takenBy: ServiceTakenBy::from((string) $this->validated('takenBy')),
            gracePeriodSeconds: (int) $this->validated('gracePeriodSeconds'),
            taxClassKey: is_string($key) ? $key : null,
            offered: $this->validated('offered', InputDefault::of(self::class, 'offered')) === true,
        );
    }
}
