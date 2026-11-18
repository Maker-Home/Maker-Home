<?php

declare(strict_types=1);

namespace App\Http\Resources\Closures;

/**
 * A page of closures (docs/design.md EVT-27), newest first.
 */
final readonly class ClosureList
{
    /**
     * @param  list<Closure>  $items  The closures.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
