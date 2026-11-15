<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

/**
 * One page of the hardware (docs/design.md D38, API-5).
 */
final readonly class HardwareList
{
    /**
     * @param  list<Hardware>  $items  The pieces, by name.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
