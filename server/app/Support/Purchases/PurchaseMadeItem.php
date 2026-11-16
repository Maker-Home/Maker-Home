<?php

declare(strict_types=1);

namespace App\Support\Purchases;

use App\Enums\Purchases\PurchaseMadeType;

/**
 * One thing completing a purchase made (docs/design.md PAY-2): its type and its public id.
 */
final readonly class PurchaseMadeItem
{
    /**
     * @param  PurchaseMadeType  $type  What it is.
     * @param  string  $id  Its public id.
     */
    public function __construct(
        public PurchaseMadeType $type,
        public string $id,
    ) {}
}
