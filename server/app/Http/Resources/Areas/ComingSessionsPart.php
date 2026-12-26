<?php

declare(strict_types=1);

namespace App\Http\Resources\Areas;

use App\Support\Contract\Example;

/**
 * The coming sessions held in an area that retiring it would move, as the preview gives them
 * (ACC-29, EVT-25): how many would move, and those the caller may read.
 */
#[Example(['total' => 2])]
final readonly class ComingSessionsPart
{
    /**
     * @param  int  $total  How many would move, whether the caller may read them or not.
     * @param  list<ComingSessionItem>  $items  Those the caller may read, by their start.
     */
    public function __construct(
        public int $total,
        public array $items,
    ) {}
}
