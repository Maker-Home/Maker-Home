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
 * The chat services that sync channels (docs/design.md SLK-4, listDirectorySyncTransports): each chat
 * plugin that is enabled and adds and removes people in channels, in name order, read page after page.
 * The Directory sync page, its form and a program's card draw their buttons and the form's Chat service
 * from it.
 */
final readonly class DirectorySyncTransports
{
    /** The most pages read: a site has a few chat plugins at most. */
    private const int PAGES = 5;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  A refused read, as a page shows it.
     */
    public function __construct(
        private ApiPool $pool,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * Every chat service that syncs channels, or the refusal of the read.
     *
     * @param  ?PendingCall<DirectorySyncTransportList>  $first  The first page, asked ({@see ask()}); null to read it here.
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
     * The first page of the chat services, added to the request's pool, as {@see all()} reads it.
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
     * @param  ?PendingCall<DirectorySyncTransportList>  $first  The first page, asked ({@see ask()}); null to read it here.
     * @return list<DirectorySyncTransport>
     */
    public function orNone(?PendingCall $first = null): array
    {
        $services = $this->all($first);

        return $services instanceof ShownRefusal ? [] : $services;
    }
}
