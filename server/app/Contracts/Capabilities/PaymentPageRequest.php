<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * Which page of a list the core asks a payment provider for (docs/design.md MIG-12).
 */
final readonly class PaymentPageRequest
{
    /** The most items one page holds. */
    public const int MAXIMUM_LIMIT = 500;

    /**
     * @param  ?string  $cursor  The `nextCursor` of the page before; null for the first page.
     * @param  int  $limit  The most items, 1 to {@see MAXIMUM_LIMIT}.
     *
     * @throws \InvalidArgumentException When the limit is out of range.
     */
    public function __construct(
        public ?string $cursor = null,
        public int $limit = 100,
    ) {
        if ($limit < 1 || $limit > self::MAXIMUM_LIMIT) {
            throw new \InvalidArgumentException('A page holds 1 to '.self::MAXIMUM_LIMIT.' items.');
        }
    }
}
