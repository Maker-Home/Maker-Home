<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Providers;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Providers\ProviderFault;
use App\Http\Resources\Providers\ProviderFaultList;
use App\Services\Integrations\ProviderFaults;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;

/**
 * List a provider's recent faults (docs/design.md INT-11, ADM-4, OPS-4): each time it threw, timed out or
 * answered nonsense at the boundary of its contract, the newest first, for as long as faults are kept.
 */
final readonly class ListProviderFaults
{
    /**
     * @param  ProviderFaults  $faults  The faults.
     */
    public function __construct(private ProviderFaults $faults) {}

    /**
     * One page of them.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  InstalledProvider  $providerId  The provider the path named.
     * @return ProviderFaultList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, InstalledProvider $providerId): ProviderFaultList|Refusal
    {
        $page = $this->faults->page($providerId, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ProviderFaultList(array_map(ProviderFault::of(...), $page->items), $page->nextCursor);
    }
}
