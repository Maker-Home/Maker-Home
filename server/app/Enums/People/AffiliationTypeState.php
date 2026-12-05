<?php

declare(strict_types=1);

namespace App\Enums\People;

/**
 * Where an affiliation type for a lower price stands (docs/design.md MEM-23), worked out from whether it was
 * retired and never stored: the state its list filters by.
 */
enum AffiliationTypeState: string
{
    /** It is offered to new affiliations and discounts. */
    case Offered = 'offered';

    /** It was retired, and is offered to no new affiliation or discount. */
    case Retired = 'retired';
}
