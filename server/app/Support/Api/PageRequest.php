<?php

declare(strict_types=1);

namespace App\Support\Api;

/**
 * Which page of a list a caller asked for (docs/design.md API-5, SEC-48): the cursor of the page before,
 * and how many items at most.
 */
final readonly class PageRequest
{
    /** How many items a page has when the caller does not say. */
    public const int DEFAULT_LIMIT = 50;

    /** The most items one page may have. */
    public const int MAXIMUM_LIMIT = 200;

    /**
     * @param  ?string  $cursor  The `nextCursor` of the page before; null for the first page.
     * @param  int  $limit  The most items, from 1 to {@see MAXIMUM_LIMIT}.
     *
     * @throws \InvalidArgumentException When the limit is outside that range; the form request refuses it first.
     */
    public function __construct(
        public ?string $cursor = null,
        public int $limit = self::DEFAULT_LIMIT,
    ) {
        if ($limit < 1 || $limit > self::MAXIMUM_LIMIT) {
            throw new \InvalidArgumentException('A page holds from 1 to '.self::MAXIMUM_LIMIT.' items.');
        }
    }
}
