<?php

declare(strict_types=1);

namespace App\Http\Resources\Pricing;

use App\Enums\Ledger\InvoiceLineKind;

/**
 * The tax class a kind of invoice line is in, as the API gives it (docs/design.md PAY-65, PAY-66).
 */
final readonly class LineKindTaxClass
{
    /**
     * @param  InvoiceLineKind  $lineKind  The kind.
     * @param  ?string  $taxClassKey  The key of its class; null for none, so its lines are not taxed.
     */
    public function __construct(
        public InvoiceLineKind $lineKind,
        public ?string $taxClassKey,
    ) {}
}
