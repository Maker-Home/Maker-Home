<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\ApiPool;
use App\ApiClient\Hardware;
use App\ApiClient\HardwareList;
use App\ApiClient\HardwareRelease;
use App\ApiClient\HardwareReleaseList;
use App\ApiClient\HardwareType;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;

/**
 * The lists the Hardware page and its forms read (docs/design.md ADM-16, HW-15): the pieces, from
 * `listHardware`, and the releases, from `listHardwareReleases`, each a page at a time up to
 * {@see MOST_PAGES} pages, saying where more were left unread. A page that reads both, or one with
 * other things, asks for each first page first ({@see askHardware()}, {@see askReleases()}) and gives it
 * to the read, so the first pages go in one round.
 */
final readonly class HardwareReads
{
    /** The most pages of one list read for one page. */
    public const int MOST_PAGES = 5;

    /** The items on one page read. */
    private const int PAGE_SIZE = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(private ApiPool $pool) {}

    /**
     * The first page of the pieces, added to the request's pool, as {@see Hardware()} reads it.
     *
     * @return PendingCall<HardwareList>
     */
    public function askHardware(bool $retired = false): PendingCall
    {
        return $this->pool->listHardware(retired: $retired ?: null, limit: self::PAGE_SIZE);
    }

    /**
     * The first page of the releases, added to the request's pool, as {@see releases()} reads it.
     *
     * @param  ?HardwareType  $type  Only this type's; null for every type's.
     * @return PendingCall<HardwareReleaseList>
     */
    public function askReleases(?HardwareType $type = null): PendingCall
    {
        return $this->pool->listHardwareReleases(type: $type, limit: self::PAGE_SIZE);
    }

    /**
     * The pieces the caller may see.
     *
     * @param  ?PendingCall<HardwareList>  $first  Their first page, asked ({@see askHardware()}); null to read it here.
     * @param  bool  $retired  The retired pieces alone, as the first page was asked; false for those not retired.
     * @return array{items: list<Hardware>, more: bool}|Refusal The pieces, and whether more were left unread; the refusal of a page.
     */
    public function hardware(?PendingCall $first = null, bool $retired = false): array|Refusal
    {
        $items = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $pages === 0 && $first !== null ? $first->answer() : $this->pool->listHardware(retired: $retired ?: null, cursor: $cursor, limit: self::PAGE_SIZE)->answer();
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
     * @param  ?PendingCall<HardwareReleaseList>  $first  Their first page, asked for the same type ({@see askReleases()}); null to read it here.
     * @return list<HardwareRelease>|Refusal The releases; the refusal of a page.
     */
    public function releases(?HardwareType $type = null, ?PendingCall $first = null): array|Refusal
    {
        $items = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $pages === 0 && $first !== null ? $first->answer() : $this->pool->listHardwareReleases(type: $type, cursor: $cursor, limit: self::PAGE_SIZE)->answer();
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
