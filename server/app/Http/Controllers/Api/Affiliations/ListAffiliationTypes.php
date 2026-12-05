<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Affiliations;

use App\Http\Requests\People\ListAffiliationTypesRequest;
use App\Http\Resources\People\AffiliationType;
use App\Services\People\AffiliationTypes;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the affiliation types for a lower price (docs/design.md MEM-23): by name, retired ones included
 * unless the state filter says otherwise. The admins who name types read it, and so do those who record affiliations,
 * and the forms that offer a type, which offer only those not retired.
 */
final readonly class ListAffiliationTypes
{
    /**
     * @param  AffiliationTypes  $types  The types.
     */
    public function __construct(private AffiliationTypes $types) {}

    /**
     * One page of the types.
     *
     * @param  ListAffiliationTypesRequest  $request  The filter and the page.
     * @return Page<AffiliationType>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListAffiliationTypesRequest $request): Page|Refusal
    {
        $page = $this->types->page($request->state(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems(array_map(AffiliationType::of(...), $page->items));
    }
}
