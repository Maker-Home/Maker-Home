<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorApplications;

/**
 * A page of instructor applications (docs/design.md EVT-41), newest first.
 */
final readonly class InstructorApplicationList
{
    /**
     * @param  list<InstructorApplication>  $items  The applications.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
