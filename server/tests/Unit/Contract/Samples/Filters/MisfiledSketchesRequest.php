<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Filters;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Filter;
use App\Support\Contract\ShownWith;

/**
 * The query of a list of sketches whose filters are declared wrong: one on a field the request does not
 * take, one on a field a row does not carry, one declared twice, and one that both reads a field and
 * says a permission of its own.
 */
#[Filter('colour')]
#[Filter('width')]
#[Filter('search', reads: 'title')]
#[Filter('search', reads: 'title')]
#[Filter('priceFrom', reads: 'price', shownWith: new ShownWith(Permission::MoneyAccountView, Permission::MoneyAccountMineView))]
final class MisfiledSketchesRequest extends ApiRequest
{
    /**
     * The filters.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'string'],
            'width' => ['sometimes', 'integer'],
            'priceFrom' => ['sometimes', 'integer'],
        ];
    }
}
