<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

/**
 * A page of the classes an instructor taught (docs/design.md INS-7), the latest submitted first.
 */
final readonly class TaughtEventList
{
    /**
     * @param  list<TaughtEvent>  $items  The classes.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
