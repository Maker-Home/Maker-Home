<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Closures;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Closures\DeclareClosureRequest;
use App\Http\Resources\Closures\Closure;
use App\Models\Broadcasts\Broadcast;
use App\Services\Closures\ClosureRepository;
use App\Services\Closures\ClosureResources;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Declare the organization closed for a period (docs/design.md EVT-27, EVT-8, MSG-12, D107): in one act,
 * each session of the period the board marks is canceled as an admin's cancel does it, with everyone
 * registered told and refunded, or its instructors are asked to decide; and the closure's announcement is
 * posted with it, as postAnnouncement posts one, shown from the declaration until the closure ends and sent
 * where it is ticked. No member is told by the closure itself: the announcement tells them. A session of the
 * period left out is kept as it is. The caller holds two permissions, both of them: the permission to
 * declare a closure, which the route asks, and the permission an announcement asks, to send a broadcast with no
 * limit to a mailing list, asked here before anything else and again of the announcement's broadcast locked.
 * An integration key given both declares one, and the closure, its announcement, and each session it cancels
 * with its registrations, refunds and voids, name the key as who did it (API-22); until the migrations that
 * keep it have run, a key is refused as unavailable.
 */
final readonly class DeclareClosure
{
    /**
     * @param  ClosureRepository  $closures  Declares it.
     * @param  ClosureResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who declares it: the caller's person, or an integration key.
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
     * Declare it.
     *
     * @param  DeclareClosureRequest  $request  The period, the reason, the announcement and the sessions.
     * @return Closure|Refusal A refusal: `noCredential` for a caller who is neither a person signed in nor a key on record;
     *                         `permissionMissing` for a caller without the permission an
     *                         announcement asks; `invalidArgument` for a period that does not end after it
     *                         starts or is longer than 366 days, a session named twice, or a session with no
     *                         instructor on record to ask; `unknownReference` naming `events.N.sessionId`
     *                         for a session that is not published, is canceled already or does not fall
     *                         in the period; `sessionEnded` for one that cannot be canceled; the
     *                         announcement's refusals, each of its fields under `announcement.`:
     *                         `unknownReference` for a place not listed, `unavailable` when a plugin
     *                         cannot list its places, `settingsNeeded`, `channelUnsupported`; each with
     *                         nothing changed; `unavailable` for a key while the update that keeps it has
     *                         not run.
     */
    public function __invoke(DeclareClosureRequest $request): Closure|Refusal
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
        $pending = $this->keyColumns->refusal($by, 'declare closures', ['closures.declared_by_integration_key_id', 'registrations.canceled_by_integration_key_id', 'refund_orders.ordered_by_integration_key_id', 'refunds.made_by_integration_key_id', 'refund_orders.confirmed_by_integration_key_id', 'invoice_adjustments.made_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $declared = $this->closures->declare($request->closure(), $by, function (Broadcast $broadcast) use ($caller): ?Refusal {
            $allowed = $this->permissions->checkAllRecords($caller, Permission::MessagesBroadcastSend);

            return $allowed instanceof Refusal ? $allowed : null;
        });

        return $declared instanceof Refusal ? $declared : $this->resources->of([$declared])[0];
    }
}
