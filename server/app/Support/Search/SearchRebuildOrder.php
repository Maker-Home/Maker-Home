<?php

declare(strict_types=1);

namespace App\Support\Search;

use App\Enums\Catalogue\SearchGroup;

/**
 * A rebuild of the search copy that was ordered (docs/design.md ADM-13, R602): what it rebuilds, and when
 * it was ordered.
 */
final readonly class SearchRebuildOrder
{
    /**
     * @param  ?SearchGroup  $group  The group it rebuilds; null for every group.
     * @param  \DateTimeImmutable  $startedAt  When it was ordered.
     */
    public function __construct(
        public ?SearchGroup $group,
        public \DateTimeImmutable $startedAt,
    ) {}
}
