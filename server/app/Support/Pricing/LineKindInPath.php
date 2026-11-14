<?php

declare(strict_types=1);

namespace App\Support\Pricing;

use App\Enums\Ledger\InvoiceLineKind;

/**
 * The kind of invoice line a path names (docs/design.md PAY-66), held as an object so the path step can
 * hand it to the operation as it hands a record.
 */
final readonly class LineKindInPath
{
    /**
     * @param  InvoiceLineKind  $kind  The kind.
     */
    public function __construct(public InvoiceLineKind $kind) {}
}
