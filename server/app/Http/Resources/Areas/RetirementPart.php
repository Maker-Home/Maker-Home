<?php

declare(strict_types=1);

namespace App\Http\Resources\Areas;

/**
 * One type of record that retiring an area would move, as the preview gives it (docs/design.md ACC-29):
 * how many would move, and by name those the caller may read, so a screen says how many more there are.
 */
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
