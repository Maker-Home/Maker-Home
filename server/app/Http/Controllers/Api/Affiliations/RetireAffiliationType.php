<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Affiliations;

use App\Http\Resources\People\AffiliationType;
use App\Models\People\AffiliationType as AffiliationTypeRecord;
use App\Services\People\AffiliationTypes;
use App\Support\Refusal;

/**
 * Retire an affiliation type for a lower price (docs/design.md MEM-23): from now on it is offered to no
 * new affiliation or discount. It is kept, and the affiliations and discounts that name it keep it, so an affiliation of it goes
 * on holding until it runs out or is ended, and a discount limited to it goes on applying to its holders.
 */
final readonly class RetireAffiliationType
{
    /**
     * @param  AffiliationTypes  $types  The types.
     */
    public function __construct(private AffiliationTypes $types) {}

    /**
     * Retire it.
     *
     * @param  AffiliationTypeRecord  $affiliationTypeId  The type the path names.
     * @return AffiliationType|Refusal A refusal with code `alreadyRetired` for a type retired already.
     */
    public function __invoke(AffiliationTypeRecord $affiliationTypeId): AffiliationType|Refusal
    {
        $type = $this->types->retire($affiliationTypeId);

        return $type instanceof Refusal ? $type : AffiliationType::of($type);
    }
}
