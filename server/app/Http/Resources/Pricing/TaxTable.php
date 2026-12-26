<?php

declare(strict_types=1);

namespace App\Http\Resources\Pricing;

use App\Enums\Ledger\InvoiceLineType;
use App\Support\Contract\AtMost;

/**
 * The tax table, as the API gives it (PAY-65 to PAY-67): every class with its taxes, and
 * the class every type of invoice line is in. A thing may set its own line apart in another class.
 */
final readonly class TaxTable
{
    /**
     * @param  list<TaxClass>  $classes  Every class, by its key.
     * @param  list<LineTypeTaxClass>  $lineTypes  Every type of line, in the catalogue's order.
     */
    public function __construct(
        public array $classes,
        #[AtMost(InvoiceLineType::class)] public array $lineTypes,
    ) {}
}
