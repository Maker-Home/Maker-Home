<?php

declare(strict_types=1);

namespace Tests\Support\Api\Operations;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Filter;

/**
 * The query of listing samples: a filter that says the field it reads, one that says nothing, an order
 * and the page.
 */
#[Filter('name')]
final class ListSamplesRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filters, the order, then the page.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string'],
            'note' => ['sometimes', 'string'],
            'sort' => ['sometimes', 'string'],
            ...$this->pageRules(),
        ];
    }
}
