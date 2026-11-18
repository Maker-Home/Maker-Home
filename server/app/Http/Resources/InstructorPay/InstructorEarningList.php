<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

/**
 * A page of lines of what instructors earned (docs/design.md INS-4, INS-5), the oldest first.
 */
final readonly class InstructorEarningList
{
    /**
     * @param  list<InstructorEarning>  $items  The lines.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
