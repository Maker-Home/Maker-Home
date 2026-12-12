<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Http\Resources\Pricing\TaxTable as TaxTableResource;
use App\Services\Pricing\TaxTableResources;

/**
 * Read the tax table (docs/design.md PAY-65 to PAY-67): every tax class with every rate of its taxes, and
 * the class each type of invoice line is in. A type in no class is not taxed, and every type starts so.
 */
final readonly class ReadTaxTable
{
    /**
     * @param  TaxTableResources  $resources  The table as its read answers it.
     */
    public function __construct(private TaxTableResources $resources) {}

    /**
     * The table.
     */
    public function __invoke(): TaxTableResource
    {
        return $this->resources->whole();
    }
}
