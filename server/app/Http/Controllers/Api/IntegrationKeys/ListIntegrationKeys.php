<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IntegrationKeys;

use App\Http\Requests\IntegrationKeys\ListIntegrationKeysRequest;
use App\Http\Resources\IntegrationKeys\IntegrationKeyList;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List the integration keys (docs/design.md INT-14, OPS-4, PRM-8): every key, the newest first, with when
 * each last called, whether one expected to call has gone quiet, and where each stands. Filtered by
 * whether a key has outlived its maker, it gives a list of the report of who may do what.
 */
final readonly class ListIntegrationKeys
{
    /**
     * @param  IntegrationKeyService  $keys  The keys.
     * @param  KeyResources  $resources  The answer for each key.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private KeyResources $resources,
    ) {}

    /**
     * One page of the keys.
     *
     * @param  ListIntegrationKeysRequest  $request  The filters and the page.
     * @return IntegrationKeyList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListIntegrationKeysRequest $request): IntegrationKeyList|Refusal
    {
        $page = $this->keys->page($request->page(), $request->quiet(), $request->revoked(), $request->outlivesMaker());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new IntegrationKeyList($this->resources->of($page->items, Caller::of($request)), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
