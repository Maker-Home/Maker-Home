<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Reimbursements;

use App\Http\Resources\Reimbursements\ReimbursementRequest;
use App\Models\Reimbursements\ReimbursementRequest as ReimbursementRequestRecord;
use App\Services\Reimbursements\ReimbursementRequestResources;

/**
 * Read one reimbursement request (docs/design.md PAY-78), as the lists answer it: to a role that reads
 * reimbursements, and to the person who asked. Anyone else is refused exactly as an id that names nothing
 * is refused them (SEC-10).
 */
final readonly class ReadReimbursementRequest
{
    /**
     * @param  ReimbursementRequestResources  $resources  The answer.
     */
    public function __construct(private ReimbursementRequestResources $resources) {}

    /**
     * The request.
     *
     * @param  ReimbursementRequestRecord  $reimbursementRequestId  The request the path names.
     */
    public function __invoke(ReimbursementRequestRecord $reimbursementRequestId): ReimbursementRequest
    {
        return $this->resources->one($reimbursementRequestId);
    }
}
