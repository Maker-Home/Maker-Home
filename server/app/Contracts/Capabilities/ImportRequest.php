<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\ImportKind;

/**
 * Which page of which records an import asks a source for (docs/design.md MIG-2).
 */
final readonly class ImportRequest
{
    /** The most records one page holds. */
    public const int MAXIMUM_LIMIT = 500;

    /**
     * @param  ImportKind  $kind  The kind of record.
     * @param  ?string  $cursor  The `nextCursor` of the page before; null for the first page.
     * @param  ?\DateTimeImmutable  $changedSince  Only records changed since then, from a source that declares it can.
     * @param  int  $limit  The most records, 1 to {@see MAXIMUM_LIMIT}.
     *
     * @throws \InvalidArgumentException When the limit is out of range.
     */
    public function __construct(
        public ImportKind $kind,
        public ?string $cursor = null,
        public ?\DateTimeImmutable $changedSince = null,
        public int $limit = 100,
    ) {
        if ($limit < 1 || $limit > self::MAXIMUM_LIMIT) {
            throw new \InvalidArgumentException('A page holds 1 to '.self::MAXIMUM_LIMIT.' records.');
        }
    }
}
