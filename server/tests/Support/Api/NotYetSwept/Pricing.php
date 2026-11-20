<?php

declare(strict_types=1);

namespace Tests\Support\Api\NotYetSwept;

/**
 * The writes of the operations in `app/Http/Controllers/Api/Pricing` that declare nothing yet of the record's
 * version tag, waiting for their sweep ({@see NotYetSweptTable}).
 */
final class Pricing
{
    /** @var list<string> The operations, by id. */
    public const array OPERATIONS = [
        'addTaxRate',
        'changeDiscountCode',
        'changeTaxClass',
        'createDiscountCode',
        'quotePrice',
        'releaseDiscountCodeClaim',
        'setItemTaxClass',
        'setLineTypeTaxClass',
    ];
}
