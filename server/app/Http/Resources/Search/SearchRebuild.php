<?php

declare(strict_types=1);

namespace App\Http\Resources\Search;

use App\Enums\Catalogue\SearchGroup;
use App\Support\Search\SearchRebuildOrder;

/**
 * A rebuild of the search copy that was ordered, as the API gives it (docs/design.md ADM-13, R602). A
 * worker carries it out afterwards; readSearchState says while it runs.
 */
final readonly class SearchRebuild
{
    /**
     * @param  ?SearchGroup  $group  The group it rebuilds. Null for every group.
     * @param  \DateTimeInterface  $startedAt  When it was ordered.
     */
    public function __construct(
        public ?SearchGroup $group,
        public \DateTimeInterface $startedAt,
    ) {}

    /**
     * The answer for an order.
     *
     * @param  SearchRebuildOrder  $order  The order.
     */
    public static function of(SearchRebuildOrder $order): self
    {
        return new self($order->group, $order->startedAt);
    }
}
