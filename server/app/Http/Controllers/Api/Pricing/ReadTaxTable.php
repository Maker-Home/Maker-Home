<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pricing;

use App\Enums\Ledger\InvoiceLineType;
use App\Http\Resources\Pricing\LineTypeTaxClass;
use App\Http\Resources\Pricing\TaxClass;
use App\Http\Resources\Pricing\TaxTable as TaxTableAnswer;
use App\Services\Pricing\TaxTable;

/**
 * Read the tax table (docs/design.md PAY-65 to PAY-67): every tax class with every rate of its taxes, and
 * the class each type of invoice line is in. A type in no class is not taxed, and every type starts so.
 */
final readonly class ReadTaxTable
{
    /**
     * @param  TaxTable  $table  The tax table.
     */
    public function __construct(private TaxTable $table) {}

    /**
     * The table.
     */
    public function __invoke(): TaxTableAnswer
    {
        $classes = [];
        foreach ($this->table->classes() as $class) {
            $classes[] = TaxClass::of($class, $this->table->ratesOf($class));
        }
        $types = [];
        foreach ($this->table->typeClasses() as $type => $class) {
            $types[] = new LineTypeTaxClass(InvoiceLineType::from($type), $class?->key);
        }

        return new TaxTableAnswer($classes, $types);
    }
}
