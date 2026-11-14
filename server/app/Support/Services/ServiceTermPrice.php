<?php

declare(strict_types=1);

namespace App\Support\Services;

use App\Enums\Memberships\PlanTerm;
use App\Support\Memberships\Money;

/**
 * One term an extra service is to be offered on (docs/design.md SVC-1, SVC-3): its length and the price
 * of one term of that length.
 */
final readonly class ServiceTermPrice
{
    /**
     * @param  PlanTerm  $term  Monthly or yearly.
     * @param  Money  $price  The price of one term of that length.
     */
    public function __construct(
        public PlanTerm $term,
        public Money $price,
    ) {}
}
