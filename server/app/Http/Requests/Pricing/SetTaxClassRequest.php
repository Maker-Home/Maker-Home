<?php

declare(strict_types=1);

namespace App\Http\Requests\Pricing;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Validator;

/**
 * The input of setting a tax class (PAY-66, PAY-72): its name, whether it is taxed, and on
 * whose advice. The class is set whole, so a field left out is not kept from before.
 */
#[Describes('Whether the lines in the class are taxed, with the taxes the class holds.', field: 'taxed')]
#[Describes('On whose advice the class is set, such as the accountant who confirmed it. Required where it is taxed; left out, no advice is recorded.', field: 'advisedBy', checkedBeyondRules: true)]
#[Example(['name' => 'Goods taken home', 'taxed' => true, 'advisedBy' => 'The accountant, by letter.'])]
#[Describes('What the class is called.', field: 'name')]
final class SetTaxClassRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:100'],
            'taxed' => ['required', 'boolean:strict'],
            'advisedBy' => ['sometimes', 'string', 'min:1', 'max:500'],
        ];
    }

    /**
     * The check the rules cannot state: a taxed class says on whose advice.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return ['advisedBy' => function (Validator $validator): void {
            if ($this->input('taxed') === true && ! $this->has('advisedBy')) {
                $validator->errors()->add('advisedBy', 'A class is taxed on somebody\'s advice: say whose.');
            }
        }];
    }

    /**
     * The class's name.
     */
    public function name(): string
    {
        return (string) $this->validated('name');
    }

    /**
     * Whether it is taxed.
     */
    public function taxed(): bool
    {
        return $this->validated('taxed') === true;
    }

    /**
     * On whose advice it is set; null where nobody's was given.
     */
    public function advisedBy(): ?string
    {
        $advisedBy = $this->validated('advisedBy');

        return is_string($advisedBy) ? $advisedBy : null;
    }
}
