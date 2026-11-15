<?php

declare(strict_types=1);

namespace App\Support\Services;

use App\Models\Payments\Charge;
use App\Models\Services\ServiceHolding;

/**
 * A take of an extra service made (docs/design.md SVC-2, SVC-3): the holding, and the charge ordered for
 * its first part of a term, or none where the price quote priced it at nothing or it was given without
 * charge.
 */
final readonly class ServiceTaken
{
    /**
     * @param  ServiceHolding  $holding  The holding.
     * @param  ?Charge  $charge  The charge ordered for it; null for none.
     */
    public function __construct(
        public ServiceHolding $holding,
        public ?Charge $charge,
    ) {}
}
