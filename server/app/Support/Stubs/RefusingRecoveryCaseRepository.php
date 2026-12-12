<?php

declare(strict_types=1);

namespace App\Support\Stubs;

use App\Contracts\Recovery\OpenRecoveryCaseRequest;
use App\Contracts\Recovery\RecoveryCaseRepository;
use App\Contracts\Stubs\StubBinding;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Support\Refusal;

/**
 * The cases of failed payments until the recovery part binds its own (docs/design.md PAY-22): none is
 * opened, and none is open.
 */
final readonly class RefusingRecoveryCaseRepository implements RecoveryCaseRepository, StubBinding
{
    /**
     * Open none.
     *
     * @param  OpenRecoveryCaseRequest  $opening  What it would be for.
     */
    #[\Override]
    public function open(OpenRecoveryCaseRequest $opening): Refusal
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
    public function findOpenCase(InvoiceLineType $type, string $forId): null
    {
        return null;
    }
}
