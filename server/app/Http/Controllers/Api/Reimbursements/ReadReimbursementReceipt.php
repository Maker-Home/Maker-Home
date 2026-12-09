<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Reimbursements;

use App\Models\Reimbursements\ReimbursementReceipt;
use App\Models\Reimbursements\ReimbursementRequest;
use App\Services\Reimbursements\ReimbursementReceipts;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;

/**
 * Read a picture of a reimbursement request's receipt, as the file (docs/design.md PAY-74, SEC-17, SEC-62): a
 * part of the request, given to whoever may read the request, the person who asked and a role that reads
 * reimbursements, and to nobody else. A receipt that is not that request's is answered not found, as one that
 * is not there. Its bytes never change under its id, and are sent decrypted, as a download a browser will not
 * run.
 */
final readonly class ReadReimbursementReceipt
{
    /**
     * @param  ReimbursementReceipts  $receipts  Gives the receipt.
     */
    public function __construct(private ReimbursementReceipts $receipts) {}

    /**
     * The receipt.
     *
     * @param  ReimbursementRequest  $reimbursementRequestId  The request the path names, which the receipt's path is resolved under.
     * @param  ReimbursementReceipt  $receiptId  The receipt of it the path names.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where the receipt's file is gone;
     *                                    `unavailable` when it cannot be given now.
     */
    public function __invoke(ReimbursementRequest $reimbursementRequestId, ReimbursementReceipt $receiptId): StoredFileDownload|Refusal
    {
        return $this->receipts->download($receiptId);
    }
}
