<?php

declare(strict_types=1);

namespace App\Http\Resources\Hardware;

/**
 * One page of the releases (docs/design.md HW-15, API-5).
 */
final readonly class HardwareReleaseList
{
    /**
     * @param  list<HardwareRelease>  $items  The releases, newest first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
