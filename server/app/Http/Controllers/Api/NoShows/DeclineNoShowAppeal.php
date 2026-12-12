<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\NoShows;

use App\Http\Requests\NoShows\NoShowReasonRequest;
use App\Http\Resources\NoShows\NoShowAppeal;
use App\Models\NoShows\NoShowAppeal as NoShowAppealRecord;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\NoShows\DecidingAdmin;
use App\Services\NoShows\NoShowAppealResources;
use App\Services\NoShows\NoShowAppeals;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Decline an appeal of a no-show that waits (docs/design.md EVT-22), with the admin's words. The person and
 * each guardian under 18 are told it was declined, and not why. It touches no block. An integration key given
 * the permission does it too, and the appeal records the key as who declined it (API-22); until the migration
 * that keeps it has run, a key is refused as unavailable.
 */
final readonly class DeclineNoShowAppeal
{
    /**
     * @param  NoShowAppeals  $appeals  Declines it.
     * @param  NoShowAppealResources  $resources  The answer.
     * @param  DecidingAdmin  $admin  Who declines it.
     * @param  KeyColumns  $keyColumns  Whether the record keeps the key yet.
     */
    public function __construct(
        private NoShowAppeals $appeals,
        private NoShowAppealResources $resources,
        private DecidingAdmin $admin,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Decline it.
     *
     * @param  NoShowReasonRequest  $request  Why.
     * @param  NoShowAppealRecord  $noShowAppealId  The appeal the path names.
     * @return NoShowAppeal|Refusal A refusal: `appealClosed` for one no longer waiting; `unavailable` for a key while the update that keeps it has not run.
     */
    public function __invoke(NoShowReasonRequest $request, NoShowAppealRecord $noShowAppealId): NoShowAppeal|Refusal
    {
        $by = $this->admin->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'decline appeals of no-shows', ['no_show_appeals.declined_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $declined = $this->appeals->decline($noShowAppealId, $by, $request->reason());

        return $declined instanceof Refusal ? $declined : $this->resources->of($declined);
    }
}
