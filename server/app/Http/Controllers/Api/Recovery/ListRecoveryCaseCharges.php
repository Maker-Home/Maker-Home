<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Recovery;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Recovery\RecoveryCaseCharge;
use App\Models\Recovery\RecoveryCase;
use App\Services\Recovery\RecoveryCaseChargesInclude;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the charges of a case of a failed payment (PAY-22, PAY-24), the oldest first: the charge that failed and
 * every charge since that pays its lines, with where each stands and why one failed. The case's read gives the
 * first page as an include, and an admin's page of the case goes on from its cursor.
 */
final readonly class ListRecoveryCaseCharges
{
    /**
     * @param  RecoveryCaseChargesInclude  $charges  The charges, paged as the case's include pages them.
     */
    public function __construct(private RecoveryCaseChargesInclude $charges) {}

    /**
     * One page of the charges.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  RecoveryCase  $recoveryCaseId  The case the path named.
     * @return Page<RecoveryCaseCharge>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, RecoveryCase $recoveryCaseId): Page|Refusal
    {
        return $this->charges->page($recoveryCaseId, $request->page());
    }
}
