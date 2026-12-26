<?php

declare(strict_types=1);

namespace App\Http\Resources\Areas;

use App\Support\Contract\Example;

/**
 * One type of record that retiring an area would move, as the preview gives it (ACC-29):
 * how many would move, and by name those the caller may read, so a caller knows how many more there are.
 */
#[Example(['total' => 3])]
final readonly class RetirementPart
{
    /**
     * @param  int  $total  How many would move, whether the caller may read them or not.
     * @param  list<RetirementItem>  $items  Those the caller may read, in the order of their names.
     */
    public function __construct(
        public int $total,
        public array $items,
    ) {}
}
