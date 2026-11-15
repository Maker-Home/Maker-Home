<?php

declare(strict_types=1);

namespace App\Http\Resources\Courses;

/**
 * One page of the courses not retired, by name (docs/design.md EVT-1, API-5).
 */
final readonly class CourseList
{
    /**
     * @param  list<Course>  $items  The courses, by name.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
