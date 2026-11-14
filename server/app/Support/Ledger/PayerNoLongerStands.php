<?php

declare(strict_types=1);

namespace App\Support\Ledger;

/**
 * Thrown inside the ledger's writer when the payer of a write, read again under its lock, was merged into
 * another person while the write was on its way (docs/design.md MEM-14, PAY-5): the write is rolled back
 * and answered as a person who is not on file is answered, and no row names the person merged away.
 */
final class PayerNoLongerStands extends \RuntimeException {}
