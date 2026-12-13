<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Join;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;

/**
 * Whether a membership that begins on a day is held until an agreement is signed (docs/design.md MEM-4,
 * CNT-7, AGR-4): whether any document that must be signed is required for membership from that day or before,
 * as listDocuments answers with `signing` (the day its `membership` value holds from, `holdsMembershipsFrom`),
 * a deleted one left out.
 * Joining asks each such agreement of a visitor; before a joining is started, this is what the join pages
 * say it asks.
 */
final readonly class JoiningAgreements
{
    /** The most pages read. */
    public const int MOST_PAGES = 5;

    /** The documents on one page read. */
    private const int PAGE_SIZE = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(private ApiPool $pool) {}

    /**
     * Whether a membership that begins on the day is held until an agreement is signed.
     *
     * @param  string  $day  The day, year-month-day, in the organization's time zone.
     * @return bool True also where the list cannot be read, or is longer than the pages read, so the steps
     *              never leave out a signing.
     */
    public function holdMembershipsOn(string $day): bool
    {
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->pool->listDocuments(signing: true, cursor: $cursor, limit: self::PAGE_SIZE)->answer();
            if ($page instanceof Refusal) {
                return true;
            }
            foreach ($page->items as $document) {
                $from = $document->signing?->holdsMembershipsFrom;
                if ($document->retiredAt === null && $from !== null && $from <= $day) {
                    return true;
                }
            }
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MOST_PAGES);

        return $cursor !== null;
    }
}
