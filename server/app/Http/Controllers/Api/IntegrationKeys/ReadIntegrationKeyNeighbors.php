<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IntegrationKeys;

use App\Http\Requests\IntegrationKeys\ReadIntegrationKeyNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\IntegrationKeys\IntegrationKeyService;

/**
 * Read where an integration key stands in the list of keys (docs/design.md ADM-1, INT-14): the keys before
 * and after it under the list's own filters and order, the newest first, its place and the total, so that a
 * key's page can step through the list it was opened from. The list shows every caller who may read it every
 * key, revoked ones among them, so the read asks the list's permission and nothing more. A key the filters no
 * longer keep keeps its place by its own order. Each neighbor is named by its name, as the list's row gives
 * it; nothing of a key's value is in the answer. The list is worked out afresh and nothing is kept.
 */
final readonly class ReadIntegrationKeyNeighbors
{
    /**
     * @param  IntegrationKeyService  $keys  The list.
     */
    public function __construct(private IntegrationKeyService $keys) {}

    /**
     * The key's place.
     *
     * @param  ReadIntegrationKeyNeighborsRequest  $request  The list's filters.
     * @param  IntegrationKey  $integrationKeyId  The key the path named.
     */
    public function __invoke(ReadIntegrationKeyNeighborsRequest $request, IntegrationKey $integrationKeyId): ListNeighbors
    {
        $neighbors = $this->keys->neighbors($integrationKeyId, $request->quiet(), $request->revoked(), $request->readsPersonalData(), $request->outlivesMaker());

        return ListNeighbors::of($neighbors->map(static fn (IntegrationKey $key): ListNeighbor => new ListNeighbor($key->publicId(), $key->name)));
    }
}
