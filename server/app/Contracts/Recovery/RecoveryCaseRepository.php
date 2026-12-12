<?php

declare(strict_types=1);

namespace App\Contracts\Recovery;

use App\Enums\Ledger\InvoiceLineType;
use App\Support\Refusal;

/**
 * The cases of failed payments (docs/design.md PAY-21 to PAY-23, PAY-34): one case for one thing's unpaid
 * lines, opened by the follow-up of the charge that failed, in that follow-up's transaction. Where a case
 * stands is derived; only an admin's closing is stored.
 *
 * Until the recovery part binds its own, the default refuses to open a case with `unavailable` and knows
 * of none.
 */
interface RecoveryCaseRepository
{
    /**
     * Open a case for one thing's unpaid lines, or answer the case already open for it.
     *
     * @param  OpenRecoveryCaseRequest  $opening  What the case is for.
     * @return string|Refusal The case's public id. Refused with `unavailable` where cases cannot be opened.
     */
    public function open(OpenRecoveryCaseRequest $opening): string|Refusal;

    /**
     * The open case of one thing, if there is one.
     *
     * @param  InvoiceLineType  $type  The type of the thing's lines.
     * @param  string  $forId  The public id of the thing.
     * @return ?string The case's public id; null where none is open.
     */
    public function findOpenCase(InvoiceLineType $type, string $forId): ?string;
}
