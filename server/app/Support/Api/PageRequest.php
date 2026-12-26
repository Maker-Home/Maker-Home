<?php

declare(strict_types=1);

namespace App\Support\Api;

/**
 * Which page of a list a caller asked for (API-5, SEC-48): the cursor of the page before,
 * how many items at most, and whether the list's total is wanted too.
 */
final readonly class PageRequest
{
    /** How many items a page has when the caller does not say. */
    public const int DEFAULT_LIMIT = 50;

    /** The most items one page may have. */
    public const int MAXIMUM_LIMIT = 200;

    /**
     * How many items a page has when the caller does not say, for a list whose largest page is this: the
     * shared size, or the largest where it is less. The form request and the contract's generator both ask it.
     *
     * @param  int  $largest  The most items the list's page may have.
     */
    public static function defaultLimit(int $largest): int
    {
        return min(self::DEFAULT_LIMIT, $largest);
    }

    /**
     * @param  ?string  $cursor  The `nextCursor` or `previousCursor` of a page of the list; null for the first page.
     * @param  int  $limit  The most items, from 1 to {@see MAXIMUM_LIMIT}, or to the largest the list declares.
     * @param  bool  $returnTotalSize  Whether the page carries the list's total; nothing is counted when it is not asked.
     * @param  int  $largest  The most items the list's page may have: {@see MAXIMUM_LIMIT}, or the cap of the catalogue that caps its rows.
     *
     * @throws \InvalidArgumentException When the limit is outside that range; the form request refuses one under 1
     *                                   and brings one over the largest down to it first (AIP-158).
     */
    public function __construct(
        public ?string $cursor = null,
        public int $limit = self::DEFAULT_LIMIT,
        public bool $returnTotalSize = false,
        int $largest = self::MAXIMUM_LIMIT,
    ) {
        if ($limit < 1 || $limit > $largest) {
            throw new \InvalidArgumentException('A page holds from 1 to '.$largest.' items.');
        }
    }
}
