<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\DirectorySyncs;

use App\ApiClient\ApiClient;
use App\ApiClient\DirectorySyncTransport;
use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;

/**
 * The chat services that sync channels (docs/design.md SLK-4, listDirectorySyncTransports): each chat
 * plugin that is enabled and adds and removes people in channels, in name order, read page after page.
 * The Directory sync page, its form and a course's card draw their buttons and the form's Chat service
 * from it.
 */
final readonly class DirectorySyncTransports
{
    /** The most pages read: a site has a few chat plugins at most. */
    private const int PAGES = 5;

    /**
     * @param  ApiClient  $api  The API.
     * @param  RefusalsForPeople  $refusals  A refused read, as a page shows it.
     */
    public function __construct(
        private ApiClient $api,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * Every chat service that syncs channels, or the refusal of the read.
     *
     * @return list<DirectorySyncTransport>|ShownRefusal
     */
    public function all(): array|ShownRefusal
    {
        $services = [];
        $cursor = null;
        for ($read = 0; $read < self::PAGES; $read++) {
            $page = $this->api->listDirectorySyncTransports(cursor: $cursor);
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
     * Every chat service that syncs channels, with none where the read was refused: a button that adds a
     * sync is then drawn disabled.
     *
     * @return list<DirectorySyncTransport>
     */
    public function orNone(): array
    {
        $services = $this->all();

        return $services instanceof ShownRefusal ? [] : $services;
    }
}
