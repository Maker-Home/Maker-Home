<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Recovery;

use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Recovery\HoldRecoveryCaseRequest;
use App\Http\Resources\Recovery\RecoveryCaseDetail;
use App\Models\Recovery\RecoveryCase;
use App\Services\Recovery\RecoveryCaseAnswers;
use App\Services\Recovery\RecoveryHolds;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Hold an open case of a failed payment (docs/design.md PAY-26): for a hardship, or for a promise to pay by
 * a day. While the hold is in force no message of the case is sent and the schedule does not retry it; a
 * method the payer saves still pays it. A hold with a day ends after that day, and the case's messages
 * start again, from the first, once. An admin presses it on the case's page. Holding it again replaces the
 * hold, and starts no message; the same reason and day again is answered as it stands. The admin who
 * holds it is named on the hold. A case recovered or ended is refused.
 */
final readonly class HoldRecoveryCase
{
    /**
     * @param  RecoveryHolds  $holds  Holds it.
     * @param  RecoveryCaseAnswers  $answers  The case as it then stands.
     * @param  PersonRecords  $people  The admin.
     */
    public function __construct(
        private RecoveryHolds $holds,
        private RecoveryCaseAnswers $answers,
        private PersonRecords $people,
    ) {}

    /**
     * Hold it.
     *
     * @param  HoldRecoveryCaseRequest  $request  Why, and the day promised.
     * @param  RecoveryCase  $recoveryCaseId  The case the path named.
     * @return RecoveryCaseDetail|Refusal The case as it now stands. A refusal with code `caseNotOpen` for a
     *                                    case recovered or ended; `permissionMissing` for a key alone,
     *                                    since a hold names the admin who made it.
     */
    public function __invoke(HoldRecoveryCaseRequest $request, RecoveryCase $recoveryCaseId): RecoveryCaseDetail|Refusal
    {
        $caller = Caller::of($request);
        $admin = $caller->personId === null ? null : $this->people->find($caller->personId->value);
        if ($admin === null) {
            return StandardRefusals::permissionMissing(Permission::MoneyRecoveryWork);
        }
        $held = $this->holds->hold($recoveryCaseId, $admin, $request->reason(), $request->expectedPaymentOn());
        if ($held instanceof Refusal) {
            return $held;
        }

        return $this->answers->whole($recoveryCaseId, $caller);
    }
}
