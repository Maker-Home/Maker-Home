<?php

declare(strict_types=1);

namespace App\Http\Resources\Pricing;

use App\Enums\Ledger\InvoiceLineType;

/**
 * The tax class a type of invoice line is in, as the API gives it (docs/design.md PAY-65, PAY-66).
 */
final readonly class LineTypeTaxClass
{
    /**
     * @param  InvoiceLineType  $lineType  The type.
     * @param  ?string  $taxClassKey  The key of its class; null for none, so its lines are not taxed.
     */
    public function __construct(
        public InvoiceLineType $lineType,
        public ?string $taxClassKey,
    ) {}
}
