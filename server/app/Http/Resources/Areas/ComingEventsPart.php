<?php

declare(strict_types=1);

namespace App\Http\Resources\Areas;

/**
 * The coming events held in an area that retiring it would move, as the preview gives them (docs/design.md
 * ACC-29, EVT-25): how many would move, and those the caller may read.
 */
final readonly class ComingEventsPart
{
    /**
     * @param  int  $total  How many would move, whether the caller may read them or not.
     * @param  list<ComingEventItem>  $items  Those the caller may read, by their next meeting's start.
     */
    public function __construct(
        public int $total,
        public array $items,
    ) {}
}
