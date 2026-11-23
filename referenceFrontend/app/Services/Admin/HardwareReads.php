<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\ApiClient;
use App\ApiClient\Hardware;
use App\ApiClient\HardwareRelease;
use App\ApiClient\HardwareType;
use App\ApiClient\Refusal;

/**
 * The lists the Hardware page and its forms read (docs/design.md ADM-16, HW-15): the pieces, from
 * `listHardware`, and the releases, from `listHardwareReleases`, each a page at a time up to
 * {@see MOST_PAGES} pages, saying where more were left unread.
 */
final readonly class HardwareReads
{
    /** The most pages of one list read for one page. */
    public const int MOST_PAGES = 5;

    /** The items on one page read. */
    private const int PAGE_SIZE = 200;

    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(private ApiClient $api) {}

    /**
     * The pieces the caller may see.
     *
     * @return array{items: list<Hardware>, more: bool}|Refusal The pieces, and whether more were left unread; the refusal of a page.
     */
    public function hardware(): array|Refusal
    {
        $items = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->api->listHardware(cursor: $cursor, limit: self::PAGE_SIZE);
            if ($page instanceof Refusal) {
                return $page;
            }
            array_push($items, ...$page->items);
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MOST_PAGES);

        return ['items' => $items, 'more' => $cursor !== null];
    }

    /**
     * The releases on file, newest first as the server lists them.
     *
     * @param  ?HardwareType  $type  Only this type's; null for every type's.
     * @return list<HardwareRelease>|Refusal The releases; the refusal of a page.
     */
    public function releases(?HardwareType $type = null): array|Refusal
    {
        $items = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->api->listHardwareReleases(type: $type, cursor: $cursor, limit: self::PAGE_SIZE);
            if ($page instanceof Refusal) {
                return $page;
            }
            array_push($items, ...$page->items);
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MOST_PAGES);

        return $items;
    }
}
