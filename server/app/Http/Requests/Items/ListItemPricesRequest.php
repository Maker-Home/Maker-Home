<?php

declare(strict_types=1);

namespace App\Http\Requests\Items;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;

/**
 * The input of listing an item's prices (SVC-1, SVC-3, API-5): only those offered now, or only those taken
 * off, and the page.
 */
#[Describes('`true` for only the prices the item may be taken at now, `false` for only those taken off, which only a caller who may manage items is given. Left out for both.', field: 'offered')]
#[Filter('offered')]
final class ListItemPricesRequest extends ApiRequest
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
        return ['offered' => ['sometimes', new QueryBoolean], ...$this->pageRules()];
    }

    /**
     * Only the prices offered now, or only those taken off; null for both.
     */
    public function offered(): ?bool
    {
        $value = $this->validated('offered');

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }
}
