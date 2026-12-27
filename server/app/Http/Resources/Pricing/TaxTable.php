<?php

declare(strict_types=1);

namespace App\Http\Resources\Pricing;

use App\Enums\Ledger\InvoiceLineType;
use App\Support\Contract\AtMost;

/**
 * The tax table, as the API gives it (PAY-65 to PAY-67): the class every type of invoice line is in. A thing
 * may set its own line apart in another class. The classes, with their taxes, are a list of their own.
 */
final readonly class TaxTable
{
    /**
     * @param  list<LineTypeTaxClass>  $lineTypes  Every type of line, in the catalogue's order.
     */
    public function __construct(
        #[AtMost(InvoiceLineType::class)] public array $lineTypes,
    ) {}
}
