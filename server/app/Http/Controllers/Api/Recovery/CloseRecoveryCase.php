<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Recovery;

use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Recovery\CloseRecoveryCaseRequest;
use App\Http\Resources\Recovery\RecoveryCaseDetail;
use App\Models\Recovery\RecoveryCase;
use App\Services\Recovery\RecoveryCaseAnswers;
use App\Services\Recovery\RecoveryClosures;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Close an open case of a failed payment, with a reason (docs/design.md PAY-22): it ends, its messages
 * stop, it is retried no more, and that it is over is announced once. The admin who closes it is named on
 * the closing. A case closed already is answered as it stands; one recovered, or ended because what it was
 * for ended, is refused. It moves no money: what the case still owes stays owed on the ledger.
 */
final readonly class CloseRecoveryCase
{
    /**
     * @param  RecoveryClosures  $closures  Closes it.
     * @param  RecoveryCaseAnswers  $answers  The case as it then stands.
     * @param  PersonRecords  $people  The admin.
     */
    public function __construct(
        private RecoveryClosures $closures,
        private RecoveryCaseAnswers $answers,
        private PersonRecords $people,
    ) {}

    /**
     * Close it.
     *
     * @param  CloseRecoveryCaseRequest  $request  Why.
     * @param  RecoveryCase  $recoveryCaseId  The case the path named.
     * @return RecoveryCaseDetail|Refusal The case as it now stands. A refusal with code `caseNotOpen` for a
     *                                    case recovered or ended; `permissionMissing` for a key alone, since
     *                                    a closing names the admin who made it.
     */
    public function __invoke(CloseRecoveryCaseRequest $request, RecoveryCase $recoveryCaseId): RecoveryCaseDetail|Refusal
    {
        $caller = Caller::of($request);
        $callerId = $caller->personId;
        $admin = $callerId === null ? null : $this->people->find($callerId->value);
        if ($admin === null) {
            return StandardRefusals::permissionMissing(Permission::MoneyRecoveryWork);
        }
        $closed = $this->closures->close($recoveryCaseId, $admin, $request->reason());
        if ($closed instanceof Refusal) {
            return $closed;
        }

        return $this->answers->whole($recoveryCaseId, $caller);
    }
}
