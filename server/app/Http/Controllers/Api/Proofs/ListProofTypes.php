<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Proofs;

use App\Http\Requests\People\ListProofTypesRequest;
use App\Http\Resources\People\ProofType;
use App\Services\People\ProofTypes;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the types of proof for a lower price (docs/design.md MEM-23): by name, retired ones included
 * unless the state filter says otherwise. The admins who name types read it, and so do those who record proofs,
 * and the forms that offer a type, which offer only those not retired.
 */
final readonly class ListProofTypes
{
    /**
     * @param  ProofTypes  $types  The types.
     */
    public function __construct(private ProofTypes $types) {}

    /**
     * One page of the types.
     *
     * @param  ListProofTypesRequest  $request  The filter and the page.
     * @return Page<ProofType>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListProofTypesRequest $request): Page|Refusal
    {
        $page = $this->types->page($request->state(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems(array_map(ProofType::of(...), $page->items));
    }
}
