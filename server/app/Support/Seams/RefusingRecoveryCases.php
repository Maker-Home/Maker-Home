<?php

declare(strict_types=1);

namespace App\Support\Seams;

use App\Contracts\Recovery\RecoveryCases;
use App\Contracts\Recovery\RecoveryOpening;
use App\Contracts\Seams\SeamDefault;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Support\Refusal;

/**
 * The cases of failed payments until the recovery part binds its own (docs/design.md PAY-22): none is
 * opened, and none is open.
 */
final readonly class RefusingRecoveryCases implements RecoveryCases, SeamDefault
{
    /**
     * Open none.
     *
     * @param  RecoveryOpening  $opening  What it would be for.
     */
    #[\Override]
    public function open(RecoveryOpening $opening): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, 'A failed payment cannot be followed up yet.', 'Nothing opens cases of failed payments in this server yet.');
    }

    /**
     * Know of none.
     *
     * @param  InvoiceLineType  $type  The type of the thing's lines.
     * @param  string  $forId  The thing.
     */
    #[\Override]
    public function openCaseOf(InvoiceLineType $type, string $forId): null
    {
        return null;
    }
}
