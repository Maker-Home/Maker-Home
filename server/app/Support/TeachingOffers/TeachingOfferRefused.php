<?php

declare(strict_types=1);

namespace App\Support\TeachingOffers;

use App\Support\Refusal;

/**
 * Accepting an offer to teach was refused part way (docs/design.md EVT-18): thrown inside its own
 * transaction, once the class is made or the instructor named, so everything written with it is undone
 * together, and caught by the teaching offers part, which answers the refusal. It never leaves that part.
 */
final class TeachingOfferRefused extends \RuntimeException
{
    /**
     * @param  Refusal  $refusal  What was refused.
     */
    public function __construct(public readonly Refusal $refusal)
    {
        parent::__construct($refusal->devMessage);
    }
}
