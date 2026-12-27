<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Enums\Ledger\InvoiceLineType;
use App\Http\Resources\Pricing\LineTypeTaxClass;
use App\Http\Resources\Pricing\TaxTable as TaxTableResource;

/**
 * The tax table as its read answers it (PAY-65 to PAY-67): the class each type of invoice line is in; the
 * classes themselves are a list of their own. The read, a write that answers the table and the
 * check of its `If-Match` (API-26) all build it here.
 */
final readonly class TaxTableResources
{
    /**
     * @param  TaxTable  $table  The tax table.
     */
    public function __construct(private TaxTable $table) {}

    /**
     * The whole table: every type of line with its class.
     */
    public function whole(): TaxTableResource
    {
        $types = [];
        foreach ($this->table->typeClasses() as $type => $class) {
            $types[] = new LineTypeTaxClass(InvoiceLineType::from($type), $class?->key);
        }

        return new TaxTableResource($types);
    }
}
