<?php

declare(strict_types=1);

namespace App\Contracts\Recovery;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Recovery\RecoveryCause;

/**
 * What a case of a failed payment is opened for (docs/design.md PAY-21, PAY-22, PAY-34, D106): the one
 * thing whose lines were not paid, its payer, those lines, why, and the charge that failed. Each thing on
 * a failed charge gets a case of its own, and its cause picks the response (PAY-21).
 */
final readonly class OpenRecoveryCaseRequest
{
    /**
     * @param  InvoiceLineType  $type  The type of the thing's lines.
     * @param  string  $forId  The public id of the thing: the membership, the holding, the donation.
     * @param  string  $payerPersonId  The public id of the person who pays for it.
     * @param  list<string>  $lineIds  The public ids of its invoice lines left unpaid.
     * @param  RecoveryCause  $cause  Why they were not paid.
     * @param  ?string  $failedChargeId  The public id of the charge that failed; null where there was nothing
     *                                   to charge, as for a payer with no saved method.
     *
     * @throws \InvalidArgumentException When no line is named, or a charge is named for a case with no
     *                                   charge, or none for a case with one.
     */
    public function __construct(
        public InvoiceLineType $type,
        public string $forId,
        public string $payerPersonId,
        public array $lineIds,
        public RecoveryCause $cause,
        public ?string $failedChargeId = null,
    ) {
        if ($lineIds === []) {
            throw new \InvalidArgumentException('A case is opened for lines left unpaid, so it names at least one.');
        }
        if ($cause->hadCharge() !== ($failedChargeId !== null)) {
            throw new \InvalidArgumentException("A case opened because {$cause->value} names the charge that failed exactly when there was one.");
        }
    }
}
