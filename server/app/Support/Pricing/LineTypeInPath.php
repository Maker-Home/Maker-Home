<?php

declare(strict_types=1);

namespace App\Support\Pricing;

use App\Enums\Ledger\InvoiceLineType;

/**
 * The type of invoice line a path names (docs/design.md PAY-66), held as an object so the path step can
 * hand it to the operation as it hands a record.
 */
final readonly class LineTypeInPath
{
    /**
     * @param  InvoiceLineType  $type  The type.
     */
    public function __construct(public InvoiceLineType $type) {}
}
