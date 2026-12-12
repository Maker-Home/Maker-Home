<?php

declare(strict_types=1);

namespace App\Services\Reimbursements;

use App\Contracts\PathRecordResolver;
use App\Models\Reimbursements\ReimbursementReceipt;
use App\Models\Reimbursements\ReimbursementRequest;

/**
 * Resolves `receiptId` in a path (docs/design.md SEC-10): a receipt of the reimbursement request that comes
 * before it in the path, by its public id, so one request's path never reaches another's receipt. Whether the
 * caller may reach it is the permission function's, asked of the request.
 */
final readonly class ReimbursementReceiptPathResolver implements PathRecordResolver
{
    /**
     * @param  ReimbursementReceipts  $receipts  The receipts.
     */
    public function __construct(private ReimbursementReceipts $receipts) {}

    /**
     * The receipt an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The request, which comes before it in the path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?ReimbursementReceipt
    {
        $request = $resolvedBefore['reimbursementRequestId'] ?? null;

        $receipt = $request instanceof ReimbursementRequest ? $this->receipts->find($request, $value) : null;

        // It belongs to its request's person, which the permission function reads of it.
        return $receipt?->setRelation('request', $request);
    }

    /**
     * The record it is a part of: it narrows to the `reimbursementRequestId` before it, and answers another's as none.
     */
    #[\Override]
    public function parentParameter(): string
    {
        return 'reimbursementRequestId';
    }
}
