<?php

declare(strict_types=1);

namespace App\Http\Requests\Pricing;

use App\Http\Requests\ApiRequest;
use App\Services\Pricing\TaxClassPathResolver;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\PartOf;
use Illuminate\Validation\Validator;

/**
 * The input of setting one of the lines of every session of a program apart in a tax class (docs/design.md
 * PAY-66, PAY-67, PAY-72): the class's key, or null to put the line back in the class of its type, and on
 * whose advice, which a taxed class requires. That the class is taxed is the tax table's to answer. Which
 * line is the path's.
 */
#[Describes('The key of the tax class to set the line of every session of the program apart in; null puts it back in the class of its type, classSeat or materialsFee. Nothing follows the last letter or digit, not even a line feed.', field: 'taxClassKey', checkedBeyondRules: true)]
#[Describes('On whose advice the program\'s line is set apart in the class, such as the accountant who confirmed it. Required where the class is taxed; left out, no advice is recorded.', field: 'advisedBy')]
#[Describes('The pricing level whose line is set apart, by its id. Left out where the program offers one level, which is then the one; required where it offers several, or the call is refused with invalidArgument.', field: 'pricingLevelId')]
#[Example(['taxClassKey' => 'goodsTakenHome', 'advisedBy' => 'The accountant, by letter.'])]
#[PartOf('pricingLevelId', 'programId')]
final class SetProgramTaxClassRequest extends ApiRequest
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
            'pricingLevelId' => ['sometimes', 'string'],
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
     * The pricing level whose line is set apart; null for the one level offered.
     */
    public function pricingLevelId(): ?string
    {
        $id = $this->validated('pricingLevelId');

        return is_string($id) ? $id : null;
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
