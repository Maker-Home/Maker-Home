<?php

declare(strict_types=1);

namespace App\Http\Resources\Courses;

use App\Support\PublicId;

/**
 * A course named in another record's answer, as a course a member completed in their directory entry
 * (docs/design.md DIR-1): its id and its name together.
 */
final readonly class CourseSummary
{
    /**
     * @param  PublicId  $id  The course's id.
     * @param  string  $name  Its name.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
    ) {}
}
