<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Affiliations;

use App\Http\Requests\People\CreateAffiliationTypeRequest;
use App\Http\Resources\People\AffiliationType;
use App\Services\People\AffiliationTypes;
use App\Support\Refusal;

/**
 * Name an affiliation type for a lower price (docs/design.md MEM-23, OPS-9), such as student. No type is
 * made by default. The idempotency key is required, so a type sent twice is made once.
 */
final readonly class CreateAffiliationType
{
    /**
     * @param  AffiliationTypes  $types  The types.
     */
    public function __construct(private AffiliationTypes $types) {}

    /**
     * Make it.
     *
     * @param  CreateAffiliationTypeRequest  $request  Its name.
     * @return AffiliationType|Refusal A refusal with code `nameTaken` for a name another type has, in any case.
     */
    public function __invoke(CreateAffiliationTypeRequest $request): AffiliationType|Refusal
    {
        $type = $this->types->create($request->name());

        return $type instanceof Refusal ? $type : AffiliationType::of($type);
    }
}
