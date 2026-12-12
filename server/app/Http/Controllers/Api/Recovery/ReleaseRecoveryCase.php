<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Recovery;

use App\Enums\Catalogue\Permission;
use App\Http\Resources\Recovery\RecoveryCaseDetail;
use App\Models\Recovery\RecoveryCase;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Recovery\RecoveryCaseResources;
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
     * @param  RecoveryCaseResources  $resources  The case as it then stands.
     * @param  ActedByCaller  $actors  Who acts: the admin, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether a hold keeps the key yet.
     */
    public function __construct(
        private RecoveryHolds $holds,
        private RecoveryCaseResources $resources,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Release it.
     *
     * @param  Request  $request  The caller.
     * @param  RecoveryCase  $recoveryCaseId  The case the path named.
     * @return RecoveryCaseDetail|Refusal The case as it now stands. A refusal with code `caseNotOpen` for a
     *                                    case recovered or ended; `unavailable` for a key while the update
     *                                    that keeps it has not run.
     */
    public function __invoke(Request $request, RecoveryCase $recoveryCaseId): RecoveryCaseDetail|Refusal
    {
        $caller = Caller::of($request);
        $admin = $this->actors->of($caller);
        if ($admin === null) {
            return StandardRefusals::permissionMissing(Permission::MoneyRecoveryCaseRelease);
        }
        $pending = $this->keyColumns->refusal($admin, 'release recovery cases', ['recovery_holds.held_by_integration_key_id', 'recovery_holds.released_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $released = $this->holds->release($recoveryCaseId, $admin);
        if ($released instanceof Refusal) {
            return $released;
        }

        return $this->resources->whole($recoveryCaseId, $caller);
    }
}
