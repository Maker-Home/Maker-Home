<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Closures;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Closures\LiftClosureRequest;
use App\Http\Resources\Closures\Closure;
use App\Models\Broadcasts\Broadcast;
use App\Models\Closures\Closure as ClosureRecord;
use App\Services\Closures\ClosureRepository;
use App\Services\Closures\ClosureResources;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Lift a closure (docs/design.md EVT-27, MSG-12): its announcement is ended where it has not ended, and the
 * reopening announcement is posted, as postAnnouncement posts one, shown from now until its end and sent
 * where it is ticked. No member is told by the closure itself: the announcement tells them. One whose
 * period has passed is lifted as any other; one lifted already is answered as it stands, with nothing
 * ended or posted. No session is restored. The caller holds the same two permissions declaring asks, both of
 * them. An integration key given both lifts one, and the closure and its reopening announcement name the
 * key as who lifted and posted it (API-22); until the migration that keeps it has run, a key is refused as
 * unavailable.
 */
final readonly class LiftClosure
{
    /**
     * @param  ClosureRepository  $closures  Lifts it.
     * @param  ClosureResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who lifts it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the records it writes keep the key yet.
     * @param  Authorizer  $permissions  Whether the caller may post the announcement, and may still send its broadcast, asked of it locked.
     */
    public function __construct(
        private ClosureRepository $closures,
        private ClosureResources $resources,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
        private Authorizer $permissions,
    ) {}

    /**
     * Lift it.
     *
     * @param  LiftClosureRequest  $request  The reopening announcement.
     * @param  ClosureRecord  $closureId  The closure the path names.
     * @return Closure|Refusal A refusal: `noCredential` for a caller who is neither a person signed in nor a key on record;
     *                         `permissionMissing` for a caller without the permission an
     *                         announcement asks; the reopening announcement's refusals, each of its fields
     *                         under `announcement.`: `unknownReference` for a place not listed,
     *                         `unavailable` when a plugin cannot list its places, `settingsNeeded`,
     *                         `channelUnsupported`; each with nothing changed; `unavailable` for a key while
     *                         the update that keeps it has not run.
     */
    public function __invoke(LiftClosureRequest $request, ClosureRecord $closureId): Closure|Refusal
    {
        $caller = Caller::of($request);
        $mayPost = $this->permissions->checkAllRecords($caller, Permission::MessagesBroadcastSend);
        if ($mayPost instanceof Refusal) {
            return $mayPost;
        }
        $by = $this->actors->signedIn($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'lift closures', ['closures.lifted_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }

        $lifted = $this->closures->lift($closureId, $by, $request->reopening(), function (Broadcast $broadcast) use ($caller): ?Refusal {
            $allowed = $this->permissions->checkAllRecords($caller, Permission::MessagesBroadcastSend);

            return $allowed instanceof Refusal ? $allowed : null;
        });

        return $lifted instanceof Refusal ? $lifted : $this->resources->of([$lifted])[0];
    }
}
