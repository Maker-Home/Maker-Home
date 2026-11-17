<?php

declare(strict_types=1);

namespace App\Http\Resources\ClassRequests;

/**
 * A page of class requests (docs/design.md EVT-17), newest first.
 */
final readonly class ClassRequestList
{
    /**
     * @param  list<ClassRequest>  $items  The requests.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
