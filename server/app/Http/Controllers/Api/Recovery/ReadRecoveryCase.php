<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Recovery;

use App\Http\Requests\Recovery\ReadRecoveryCaseRequest;
use App\Http\Resources\Recovery\RecoveryCaseDetail;
use App\Models\Recovery\RecoveryCase;
use App\Services\Includes\IncludeReader;
use App\Services\Recovery\RecoveryCaseResources;
use App\Support\Api\Caller;

/**
 * Read a case of a failed payment (docs/design.md PAY-22, PAY-24, PAY-26, R172): what it is for, why it
 * opened, where it stands now, what it still owes and on which invoices, the charges that tried to pay
 * them and the day its next retry is due. The payer reads their own, and the adults on their household's
 * account read it too; the page a case's link opens reads it with the link's token, which reaches this
 * case, its invoices and its charges and nothing else of the payer (SEC-32). An admin's page of the case
 * reads it with what comes next, when its link was last opened, the last message and the last contact,
 * and the hold in force. Who else may is the permission function's (PRM-15).
 *
 * A caller names in `include` what to give beside the case (API-25, R577, R579): its messages and its
 * notes, each the first page of its own list, which goes on from the page's `nextCursor`. The answer then
 * carries `included`, `includable` and `includeWaiting`. An include the caller may not be given is left
 * out, and the call is never refused for it. Without `include` the case alone is answered.
 */
final readonly class ReadRecoveryCase
{
    /**
     * @param  RecoveryCaseResources  $resources  The case as it stands.
     * @param  IncludeReader  $includes  Gives the includes named.
     */
    public function __construct(
        private RecoveryCaseResources $resources,
        private IncludeReader $includes,
    ) {}

    /**
     * The case.
     *
     * @param  ReadRecoveryCaseRequest  $request  The includes named, and the caller.
     * @param  RecoveryCase  $recoveryCaseId  The case the path named.
     */
    public function __invoke(ReadRecoveryCaseRequest $request, RecoveryCase $recoveryCaseId): RecoveryCaseDetail
    {
        $caller = Caller::of($request);
        $included = $request->sentInclude() ? $this->includes->read($caller, $recoveryCaseId, $recoveryCaseId->publicId(), $request->includes()) : null;

        return $this->resources->whole($recoveryCaseId, $caller, $included);
    }
}
