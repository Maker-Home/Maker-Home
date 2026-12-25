<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Affiliations;

use App\Http\Resources\People\AffiliationType;
use App\Models\People\AffiliationType as AffiliationTypeRecord;

/**
 * Read an affiliation type for a lower price (MEM-23), retired or not.
 *
 * A retired type is offered to no new affiliation or discount, and the affiliations and discounts that
 * name it go on showing its name.
 */
final readonly class ReadAffiliationType
{
    /**
     * Read it.
     *
     * @param  AffiliationTypeRecord  $affiliationTypeId  The type the path names.
     */
    public function __invoke(AffiliationTypeRecord $affiliationTypeId): AffiliationType
    {
        return AffiliationType::of($affiliationTypeId);
    }
}
