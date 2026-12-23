<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\DirectorySyncs;

use App\ApiClient\ApiPool;
use App\ApiClient\DirectorySyncTransport;
use App\ApiClient\DirectorySyncTransportList;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;

/**
 * The chat services that sync channels: each chat plugin that is enabled and adds and removes people in
 * channels, in name order, read page after page (SLK-4).
 */
final readonly class DirectorySyncTransports
{
    /** The most pages read: a site has a few chat plugins at most. */
    private const int PAGES = 5;

    /**
     * @param  RefusalsForPeople  $refusals  A refused read, as a page shows it.
     */
    public function __construct(
        private ApiPool $pool,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * Every chat service that syncs channels, or the refusal of the read.
     *
     * @param  ?PendingCall<DirectorySyncTransportList>  $first  The first page, asked; null to read it here.
     * @return list<DirectorySyncTransport>|ShownRefusal
     */
    public function all(?PendingCall $first = null): array|ShownRefusal
    {
        $services = [];
        $cursor = null;
        for ($read = 0; $read < self::PAGES; $read++) {
            $page = $read === 0 && $first !== null ? $first->answer() : $this->pool->listDirectorySyncTransports(cursor: $cursor)->answer();
            if ($page instanceof Refusal) {
                return $this->refusals->forPerson($page, 'listDirectorySyncTransports');
            }
            array_push($services, ...$page->items);
            $cursor = $page->nextCursor;
            if ($cursor === null) {
                break;
            }
        }

        return $services;
    }

    /**
     * The first page of the chat services, added to the request's pool.
     *
     * @return PendingCall<DirectorySyncTransportList>
     */
    public function ask(): PendingCall
    {
        return $this->pool->listDirectorySyncTransports();
    }

    /**
     * Every chat service that syncs channels, with none where the read was refused: a button that adds a
     * sync is then drawn disabled.
     *
     * @param  ?PendingCall<DirectorySyncTransportList>  $first  The first page, asked; null to read it here.
     * @return list<DirectorySyncTransport>
     */
    public function orNone(?PendingCall $first = null): array
    {
        $services = $this->all($first);

        return $services instanceof ShownRefusal ? [] : $services;
    }
}
