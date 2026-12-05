<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Enums\People\AffiliationTypeState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing the affiliation types for a lower price (docs/design.md MEM-23, ADM-1): their
 * state, optional, and the page.
 */
#[Filter('state', reads: 'retiredAt')]
#[Describes('Only the types in this state: offered, or retired. Every type where it is left out.', field: 'state')]
final class ListAffiliationTypesRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filter, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'state' => ['sometimes', Rule::enum(AffiliationTypeState::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * The state of the types asked for; null for every type.
     */
    public function state(): ?AffiliationTypeState
    {
        $state = $this->validated('state');

        return is_string($state) ? AffiliationTypeState::from($state) : null;
    }
}
