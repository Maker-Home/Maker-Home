<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Http\Requests\RetiredFilter;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\InputDefault;

/**
 * The input of listing the affiliation types for a lower price (docs/design.md MEM-23, ADM-1): the
 * offered ones, or the retired ones alone, and the page.
 */
#[Describes(RetiredFilter::WORDS, field: RetiredFilter::FIELD)]
#[InputDefault(RetiredFilter::FIELD, false)]
#[Filter(RetiredFilter::FIELD, reads: 'retiredAt')]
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
        return [...RetiredFilter::rules(), ...$this->pageRules()];
    }

    /**
     * Whether the retired types alone are asked for; false for the offered ones.
     */
    public function retired(): bool
    {
        return RetiredFilter::of($this);
    }
}
