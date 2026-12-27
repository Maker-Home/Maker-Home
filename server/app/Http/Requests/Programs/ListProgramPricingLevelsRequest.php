<?php

declare(strict_types=1);

namespace App\Http\Requests\Programs;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Http\Requests\RetiredFilter;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\InputDefault;

/**
 * The input of listing a program's pricing levels (EVT-43, API-5): those in force, or the retired ones alone,
 * and the page.
 */
#[Describes(RetiredFilter::WORDS, field: RetiredFilter::FIELD)]
#[InputDefault(RetiredFilter::FIELD, false)]
#[Filter(RetiredFilter::FIELD)]
final class ListProgramPricingLevelsRequest extends ApiRequest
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
     * Whether the retired levels alone are asked for; false for those in force.
     */
    public function retired(): bool
    {
        return RetiredFilter::of($this);
    }
}
