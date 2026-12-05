<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Affiliations;

use App\Http\Resources\People\AffiliationType;
use App\Models\People\AffiliationType as AffiliationTypeRecord;

/**
 * Read an affiliation type for a lower price (docs/design.md MEM-23), retired or not.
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
