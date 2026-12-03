<?php

declare(strict_types=1);

namespace App\Enums\People;

/**
 * Where a type of proof for a lower price stands (docs/design.md MEM-23), worked out from whether it was
 * retired and never stored: the state its list filters by.
 */
enum ProofTypeState: string
{
    /** It is offered to new proofs and discounts. */
    case Offered = 'offered';

    /** It was retired, and is offered to no new proof or discount. */
    case Retired = 'retired';
}
