<?php

declare(strict_types=1);

namespace App\Http\Requests\Pricing;

use App\Http\Requests\ApiRequest;
use App\Services\Pricing\TaxClassPathResolver;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Validator;

/**
 * The input of setting an extra service's lines apart in a tax class (docs/design.md PAY-66, PAY-67,
 * PAY-72): the class's key, or null to put them back in the class of their type of line, and on whose
 * advice, which a taxed class requires. That the class is taxed is the tax table's to answer.
 */
#[Describes('The key of the tax class to set the service\'s lines apart in; null puts them back in the class of the type of line serviceTerm. Nothing follows the last letter or digit, not even a line feed.', field: 'taxClassKey', checkedBeyondRules: true)]
#[Describes('On whose advice the service is set apart in the class, such as the accountant who confirmed it. Required where the class is taxed; left out, no advice is recorded.', field: 'advisedBy')]
#[Example(['taxClassKey' => 'goodsTakenHome', 'advisedBy' => 'The accountant, by letter.'])]
final class SetServiceTaxClassRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'taxClassKey' => ['present', 'nullable', 'string', 'max:'.TaxClassPathResolver::KEY_MAX_LENGTH, 'regex:/'.TaxClassPathResolver::KEY_PATTERN.'/'],
            'advisedBy' => ['sometimes', 'string', 'min:1', 'max:500'],
        ];
    }

    /**
     * The check the rules cannot state: the key's pattern is run with `D`, so a line feed after the key is
     * refused as the contract's pattern refuses it, where the rule's `$` lets it through.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return ['taxClassKey' => function (Validator $validator): void {
            $key = $this->input('taxClassKey');
            if (is_string($key) && preg_match('/'.TaxClassPathResolver::KEY_PATTERN.'/D', $key) !== 1) {
                $validator->errors()->add('taxClassKey', 'A key is a lower-case letter, then letters and digits, and nothing after them.');
            }
        }];
    }

    /**
     * The class's key; null for none.
     */
    public function taxClassKey(): ?string
    {
        $key = $this->validated('taxClassKey');

        return is_string($key) ? $key : null;
    }

    /**
     * On whose advice; null where nobody's was given.
     */
    public function advisedBy(): ?string
    {
        $advisedBy = $this->validated('advisedBy');

        return is_string($advisedBy) ? $advisedBy : null;
    }
}
