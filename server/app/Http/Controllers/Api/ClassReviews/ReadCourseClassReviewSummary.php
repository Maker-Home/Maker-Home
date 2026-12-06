<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ClassReviews;

use App\Http\Resources\ClassReviews\ClassReviewSummary;
use App\Models\Courses\Course;
use App\Services\ClassReviews\ClassReviewSummaries;
use App\Support\Courses\CourseForAudience;

/**
 * Read what the reviews of a course's classes say, naming nobody (docs/design.md EVT-47): the summary on the
 * course's page in the portal for its instructors, and for an admin who views every review. It merges every
 * class's reviews, so it is a read of its own. A class under the organization's fewest answered reviews
 * gives its counts alone.
 */
final readonly class ReadCourseClassReviewSummary
{
    /**
     * @param  ClassReviewSummaries  $summaries  The summary.
     */
    public function __construct(private ClassReviewSummaries $summaries) {}

    /**
     * The summary.
     *
     * @param  Course|CourseForAudience  $courseId  The course the path names.
     */
    public function __invoke(Course|CourseForAudience $courseId): ClassReviewSummary
    {
        return $this->summaries->of(CourseForAudience::courseOf($courseId));
    }
}
