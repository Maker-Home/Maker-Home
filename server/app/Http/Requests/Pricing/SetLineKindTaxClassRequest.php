<?php

declare(strict_types=1);

namespace App\Http\Requests\Pricing;

use App\Http\Requests\ApiRequest;
use App\Services\Pricing\TaxClassPathResolver;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of putting a kind of invoice line in a tax class (docs/design.md PAY-65, PAY-66): the class's
 * key, or null to put the kind in no class, so its lines are not taxed.
 */
#[Describes('The key of the tax class to put the kind in; null for none, so its lines are not taxed.', field: 'taxClassKey')]
#[Example(['taxClassKey' => 'goodsTakenHome'])]
final class SetLineKindTaxClassRequest extends ApiRequest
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
        ];
    }

    /**
     * The class's key; null for none.
     */
    public function taxClassKey(): ?string
    {
        $key = $this->validated('taxClassKey');

        return is_string($key) ? $key : null;
    }
}
