<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Recovery;

use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Recovery\RecoveryCaseDetail;
use App\Models\Recovery\RecoveryCase;
use App\Services\Recovery\RecoveryCaseAnswers;
use App\Services\Recovery\RecoveryHolds;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Release the hold of an open case of a failed payment (docs/design.md PAY-26): its messages start again,
 * from the first, counted from the release, and the schedule may retry it again. An admin presses it on
 * the case's page. A case with no hold is answered as it stands. The admin who releases it is named on the
 * hold. A case recovered or ended is refused.
 */
final readonly class ReleaseRecoveryCase
{
    /**
     * @param  RecoveryHolds  $holds  Releases it.
     * @param  RecoveryCaseAnswers  $answers  The case as it then stands.
     * @param  PersonRecords  $people  The admin.
     */
    public function __construct(
        private RecoveryHolds $holds,
        private RecoveryCaseAnswers $answers,
        private PersonRecords $people,
    ) {}

    /**
     * Release it.
     *
     * @param  Request  $request  The caller.
     * @param  RecoveryCase  $recoveryCaseId  The case the path named.
     * @return RecoveryCaseDetail|Refusal The case as it now stands. A refusal with code `caseNotOpen` for a
     *                                    case recovered or ended; `permissionMissing` for a key alone, since
     *                                    a release names the admin who made it.
     */
    public function __invoke(Request $request, RecoveryCase $recoveryCaseId): RecoveryCaseDetail|Refusal
    {
        $caller = Caller::of($request);
        $admin = $caller->personId === null ? null : $this->people->find($caller->personId->value);
        if ($admin === null) {
            return StandardRefusals::permissionMissing(Permission::MoneyRecoveryWork);
        }
        $released = $this->holds->release($recoveryCaseId, $admin);
        if ($released instanceof Refusal) {
            return $released;
        }

        return $this->answers->whole($recoveryCaseId, $caller);
    }
}
