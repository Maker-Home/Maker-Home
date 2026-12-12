<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Enums\Ledger\InvoiceLineType;
use App\Http\Resources\Pricing\LineTypeTaxClass;
use App\Http\Resources\Pricing\TaxClass;
use App\Http\Resources\Pricing\TaxTable as TaxTableResource;

/**
 * The tax table as its read answers it (docs/design.md PAY-65 to PAY-67): every tax class with every rate of
 * its taxes, and the class each type of invoice line is in. The read, a write that answers the table and the
 * check of its `If-Match` (API-26) all build it here.
 */
final readonly class TaxTableResources
{
    /**
     * @param  TaxTable  $table  The tax table.
     */
    public function __construct(private TaxTable $table) {}

    /**
     * The whole table.
     */
    public function whole(): TaxTableResource
    {
        $classes = [];
        foreach ($this->table->classes() as $class) {
            $classes[] = TaxClass::of($class, $this->table->ratesOf($class));
        }
        $types = [];
        foreach ($this->table->typeClasses() as $type => $class) {
            $types[] = new LineTypeTaxClass(InvoiceLineType::from($type), $class?->key);
        }

        return new TaxTableResource($classes, $types);
    }
}
