<?php

declare(strict_types=1);

namespace App\Http\Requests\DiscountCodeClaims;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;

/**
 * The input of listing a discount code's claims (PAY-17): only one order's, and only those released or not, each
 * if wanted, and the page.
 */
#[Describes('Only the claims of the order with this reference, of any type, as each claim gives it in orderReference; left out, every claim of the code.', field: 'orderReference')]
#[Describes('Only the claims released, with `true`, or only those that stand, with `false`. Left out for both.', field: 'released')]
#[Filter('orderReference')]
#[Filter('released', reads: 'releasedAt')]
final class ListDiscountCodeClaimsRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filter, and the paging fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'orderReference' => ['sometimes', 'string', 'min:1', 'max:200'],
            'released' => ['sometimes', new QueryBoolean],
            ...$this->pageRules(),
        ];
    }

    /** Only the claims released, or only those that stand; null for both. */
    public function released(): ?bool
    {
        return $this->has('released') ? $this->boolean('released') : null;
    }

    /**
     * The order's reference asked for; null for every claim.
     */
    public function orderReference(): ?string
    {
        $reference = $this->validated('orderReference');

        return is_string($reference) ? $reference : null;
    }
}
