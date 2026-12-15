<?php

declare(strict_types=1);

namespace App\Http\Resources\Programs;

/**
 * The roster types declared, in the order declared (docs/design.md EVT-1). They are few, so they come
 * whole, in one answer.
 */
final readonly class RosterTypeList
{
    /**
     * @param  list<RosterType>  $items  The types, in the order declared.
     */
    public function __construct(
        public array $items,
    ) {}
}
