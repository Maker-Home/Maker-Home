<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Filters;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Filter;
use App\Support\Contract\ShownWith;

/**
 * The query of a list of sketches whose filters say what each reads: a field every caller sees, a field
 * shown with a permission by another name, one shown with either of two, one the list's own permission
 * shows, and one on what a row does not carry; and one filter that says nothing.
 */
#[Filter('search', reads: 'title')]
#[Filter('priceFrom', reads: 'price')]
#[Filter('noted', reads: 'notes')]
#[Filter('listNoted', reads: 'listNote')]
#[Filter('paid', shownWith: new ShownWith(Permission::MoneyPaymentMethodView, Permission::MoneyPaymentMethodMineView))]
final class FilteredSketchesRequest extends ApiRequest
{
    /**
     * The filters and the order.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'string'],
            'priceFrom' => ['sometimes', 'integer'],
            'noted' => ['sometimes', 'string'],
            'listNoted' => ['sometimes', 'string'],
            'paid' => ['sometimes', 'string'],
            'shared' => ['sometimes', 'string'],
            'sort' => ['sometimes', 'string'],
        ];
    }
}
