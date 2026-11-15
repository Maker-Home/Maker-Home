<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Recovery;

use App\Http\Resources\Recovery\RecoveryCaseDetail;
use App\Models\Recovery\RecoveryCase;
use App\Services\Recovery\RecoveryReader;

/**
 * Read a case of a failed payment (docs/design.md PAY-22, PAY-24, PAY-26): what it is for, why it opened,
 * where it stands now, what it still owes and on which invoices, the charges that tried to pay them and the
 * day its next retry is due. The payer reads their own, and the adults on their household's account read
 * it too; the page a case's link opens reads it with the link's token, which reaches this case, its
 * invoices and its charges and nothing else of the payer (SEC-32). Who else may is the permission
 * function's (PRM-15).
 */
final readonly class ReadRecoveryCase
{
    /**
     * @param  RecoveryReader  $reader  The case as it stands.
     */
    public function __construct(private RecoveryReader $reader) {}

    /**
     * The case.
     *
     * @param  RecoveryCase  $recoveryCaseId  The case the path named.
     */
    public function __invoke(RecoveryCase $recoveryCaseId): RecoveryCaseDetail
    {
        return RecoveryCaseDetail::of($this->reader->view($recoveryCaseId));
    }
}
