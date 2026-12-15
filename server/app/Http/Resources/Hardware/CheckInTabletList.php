<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

/**
 * The check-in tablets that are not retired, by name (docs/design.md HW-11), as a session's page lists them
 * for pointing. They are few, so they come whole, in one answer.
 */
final readonly class CheckInTabletList
{
    /**
     * @param  list<CheckInTablet>  $items  The tablets, by name.
     */
    public function __construct(
        public array $items,
    ) {}
}
