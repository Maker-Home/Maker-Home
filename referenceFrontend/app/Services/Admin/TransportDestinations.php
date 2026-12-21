<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\ApiPool;
use App\ApiClient\MessageDestination;
use App\ApiClient\Refusal;

/**
 * Every destination a message transport lists (docs/design.md MSG-12, SLK-1), as `listDestinations` answers
 * them, read page after page in pages of the largest size until a page carries no next cursor, up to the
 * 2,000 a transport lists: one call a page, in the request that draws the form or the page. A plugin's page
 * and each form that offers the destinations as ticks read them here.
 */
final readonly class TransportDestinations
{
    /** The page asked for, as large as a list gives. */
    private const int PAGE_SIZE = 200;

    /** The most pages read: the 2,000 destinations a transport lists. */
    private const int MOST_PAGES = 10;

    /**
     * @param  ApiPool  $pool  The request's reads.
     */
    public function __construct(private ApiPool $pool) {}

    /**
     * Every destination the transport lists, in its order, and whether it holds more than it lists.
     *
     * @param  string  $pluginId  The message transport's id.
     * @return array{items: list<MessageDestination>, more: bool}|Refusal The refusal of the first page that is refused.
     */
    public function all(string $pluginId): array|Refusal
    {
        $items = [];
        $more = false;
        $cursor = null;
        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            $listed = $this->pool->listDestinations($pluginId, $cursor, self::PAGE_SIZE, $page === 0 ? true : null)->answer();
            if ($listed instanceof Refusal) {
                return $listed;
            }
            $items = [...$items, ...$listed->items];
            $more = $more || $listed->totalSizeIsMore === true;
            $cursor = $listed->nextCursor;
            if ($cursor === null) {
                break;
            }
        }

        return ['items' => $items, 'more' => $more];
    }
}
