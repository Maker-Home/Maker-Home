<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Http\Resources\Pricing\TaxTable as TaxTableResource;
use App\Services\Pricing\TaxTableResources;

/**
 * Read the tax table (PAY-65 to PAY-67): the class each type of invoice line is in. A type in no class is not
 * taxed, and every type starts so. The admin's page of the tax table reads it when it opens.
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
