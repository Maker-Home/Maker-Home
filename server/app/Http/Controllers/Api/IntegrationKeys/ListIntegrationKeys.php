<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IntegrationKeys;

use App\Http\Requests\IntegrationKeys\ListIntegrationKeysRequest;
use App\Http\Resources\IntegrationKeys\IntegrationKey;
use App\Http\Resources\IntegrationKeys\IntegrationKeyList;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyHealth;
use App\Support\Refusal;

/**
 * List the integration keys (docs/design.md INT-14, OPS-4, PRM-8): every key, the newest first, with when
 * each last called and whether one expected to call has gone quiet.
 */
final readonly class ListIntegrationKeys
{
    /**
     * @param  IntegrationKeyService  $keys  The keys.
     * @param  KeyHealth  $health  When each last called and whether it is quiet.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private KeyHealth $health,
    ) {}

    /**
     * One page of the keys.
     *
     * @param  ListIntegrationKeysRequest  $request  The filters and the page.
     * @return IntegrationKeyList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListIntegrationKeysRequest $request): IntegrationKeyList|Refusal
    {
        $page = $this->keys->page($request->page(), $request->quiet(), $request->revoked());
        if ($page instanceof Refusal) {
            return $page;
        }
        $health = $this->health->of($page->items);
        $items = [];
        foreach ($page->items as $key) {
            $items[] = IntegrationKey::of($key, $health[$key->id]);
        }

        return new IntegrationKeyList($items, $page->nextCursor);
    }
}
