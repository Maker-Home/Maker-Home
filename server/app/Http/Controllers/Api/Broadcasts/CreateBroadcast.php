<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Broadcasts;

use App\Http\Requests\Broadcasts\CreateBroadcastRequest;
use App\Http\Resources\Broadcasts\Broadcast;
use App\Services\Broadcasts\BroadcastRepository;
use App\Services\Broadcasts\BroadcastResources;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Make a broadcast (docs/design.md MSG-4, D201): an admin's new message to mailing lists, made a draft, with as
 * much of it as is written so far. Whether it can be sent is judged when its send is ordered. The
 * idempotency key is required, so a broadcast sent twice is made once.
 *
 * An integration key given the permission makes a broadcast as an admin does, and the broadcast records the key as
 * who made it (API-22). Until the migration that keeps the key has run, a key is refused as unavailable.
 */
final readonly class CreateBroadcast
{
    /**
     * @param  BroadcastRepository  $broadcasts  The broadcasts.
     * @param  BroadcastResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who makes it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the broadcast keeps the key yet.
     */
    public function __construct(
        private BroadcastRepository $broadcasts,
        private BroadcastResources $resources,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Make it.
     *
     * @param  CreateBroadcastRequest  $request  The broadcast.
     * @return Broadcast|Refusal A refusal with code `unknownReference` naming the field for a list that is not
     *                           on record or was deleted, or a shared place at no transport that posts to one;
     *                           `unavailable` for a key while the update that keeps it has not run.
     */
    public function __invoke(CreateBroadcastRequest $request): Broadcast|Refusal
    {
        $caller = Caller::of($request);
        $maker = $this->actors->of($caller);
        if ($maker === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($maker, 'make broadcasts', ['broadcasts.made_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $broadcast = $this->broadcasts->create($request->writing(), $maker);

        return $broadcast instanceof Refusal ? $broadcast : $this->resources->one($broadcast, $caller);
    }
}
