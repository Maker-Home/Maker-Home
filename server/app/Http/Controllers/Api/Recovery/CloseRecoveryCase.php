<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Recovery;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\Recovery\CloseRecoveryCaseRequest;
use App\Http\Resources\Recovery\RecoveryCaseDetail;
use App\Models\Recovery\RecoveryCase;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Recovery\RecoveryCaseResources;
use App\Services\Recovery\RecoveryClosures;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Close an open case of a failed payment, with a reason (docs/design.md PAY-22): it ends, its messages
 * stop, it is retried no more, and that it is over is announced once. The admin who closes it is named on
 * the closing, or the integration key given the permission that closes it (API-22); until the migration
 * that keeps the key has run, a key is refused as unavailable. A case closed already is answered as it
 * stands; one recovered, or ended because what it was for ended, is refused. It moves no money: what the
 * case still owes stays owed on the ledger.
 */
final readonly class CloseRecoveryCase
{
    /**
     * @param  RecoveryClosures  $closures  Closes it.
     * @param  RecoveryCaseResources  $resources  The case as it then stands.
     * @param  ActedByCaller  $actors  Who closes it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether a closing keeps the key yet.
     */
    public function __construct(
        private RecoveryClosures $closures,
        private RecoveryCaseResources $resources,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Close it.
     *
     * @param  CloseRecoveryCaseRequest  $request  Why.
     * @param  RecoveryCase  $recoveryCaseId  The case the path named.
     * @return RecoveryCaseDetail|Refusal The case as it now stands. A refusal with code `caseNotOpen` for a
     *                                    case recovered or ended; `permissionMissing` for a caller who is
     *                                    neither a person on file nor a key; `unavailable` for a key while
     *                                    the update that keeps it has not run.
     */
    public function __invoke(CloseRecoveryCaseRequest $request, RecoveryCase $recoveryCaseId): RecoveryCaseDetail|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::permissionMissing(Permission::MoneyRecoveryCaseClose);
        }
        $pending = $this->keyColumns->refusal($by, 'close recovery cases', ['recovery_closures.closed_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $closed = $this->closures->close($recoveryCaseId, $by, $request->reason());
        if ($closed instanceof Refusal) {
            return $closed;
        }

        return $this->resources->whole($recoveryCaseId, $caller);
    }
}
