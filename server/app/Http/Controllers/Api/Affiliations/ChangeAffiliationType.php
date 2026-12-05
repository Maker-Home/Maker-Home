<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Affiliations;

use App\Http\Requests\People\ChangeAffiliationTypeRequest;
use App\Http\Resources\People\AffiliationType;
use App\Models\People\AffiliationType as AffiliationTypeRecord;
use App\Services\People\AffiliationTypes;
use App\Support\Refusal;

/**
 * Rename an affiliation type for a lower price (docs/design.md MEM-23). A retired type is renamed too, since
 * the affiliations and discounts that name it go on showing its name. A name that is the one it has changes nothing.
 */
final readonly class ChangeAffiliationType
{
    /**
     * @param  AffiliationTypes  $types  The types.
     */
    public function __construct(private AffiliationTypes $types) {}

    /**
     * Rename it.
     *
     * @param  ChangeAffiliationTypeRequest  $request  Its new name.
     * @param  AffiliationTypeRecord  $affiliationTypeId  The type the path names, retired or not.
     * @return AffiliationType|Refusal A refusal with code `nameTaken` for a name another type has, in any case.
     */
    public function __invoke(ChangeAffiliationTypeRequest $request, AffiliationTypeRecord $affiliationTypeId): AffiliationType|Refusal
    {
        $type = $this->types->rename($affiliationTypeId, $request->name());

        return $type instanceof Refusal ? $type : AffiliationType::of($type);
    }
}
