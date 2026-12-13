<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\Imports\ImportLinkType;
use App\Models\Courses\Course;

/**
 * The courses an import made, for the one-off that has their classes ask for a review (docs/design.md
 * EVT-47, MIG-6): each course in use that a live link of type `course` from any source leads to.
 */
final readonly class ImportedCourseReviews
{
    /**
     * @param  ImportLinks  $links  The sources' links to courses.
     */
    public function __construct(private ImportLinks $links) {}

    /**
     * The courses an import made that are in use, in name order.
     *
     * @return list<Course>
     */
    public function of(): array
    {
        $courses = [];
        foreach (array_chunk($this->links->linkedOfTypeFromAnySource(ImportLinkType::Course), 1000) as $chunk) {
            array_push($courses, ...Course::query()->whereIn('id', $chunk)->whereNull('retired_at')->get()->all());
        }
        usort($courses, static fn (Course $one, Course $other): int => [$one->name, $one->id] <=> [$other->name, $other->id]);

        return $courses;
    }
}
