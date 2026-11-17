<?php

declare(strict_types=1);

namespace App\Http\Resources\Pricing;

/**
 * The tax class an extra item's lines are set apart in, as the API gives it (docs/design.md PAY-66,
 * PAY-67).
 */
final readonly class ItemTaxClass
{
    /**
     * @param  string  $itemId  The item's id.
     * @param  ?string  $taxClassKey  The key of the class its lines are set apart in; null for the class of
     *                                the type of line `itemTerm`.
     */
    public function __construct(
        public string $itemId,
        public ?string $taxClassKey,
    ) {}
}
