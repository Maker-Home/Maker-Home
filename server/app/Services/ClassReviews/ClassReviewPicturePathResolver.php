<?php

declare(strict_types=1);

namespace App\Services\ClassReviews;

use App\Contracts\PathRecordResolver;
use App\Models\ClassReviews\ClassReview;
use App\Models\ClassReviews\ClassReviewPicture;
use App\Models\Courses\Course;
use App\Support\Courses\CourseForAudience;

/**
 * Resolves `classReviewPictureId` in a path (docs/design.md EVT-47, SEC-10): a picture by its public id under its
 * own collection; a picture of the review that comes before it; or an approved picture of a review of a class of
 * the course that comes before it, so one record's path never reaches another's picture and a course's path never
 * reaches one not approved. It only joins its own record to the one before it, so the picture is judged as a first
 * record, by its own person, link and course ({@see ClassReviewPicture}).
 */
final readonly class ClassReviewPicturePathResolver implements PathRecordResolver
{
    /** The path parameter that names a picture. */
    public const string PARAMETER = 'classReviewPictureId';

    /**
     * @param  ClassReviewPictures  $pictures  The pictures.
     */
    public function __construct(private ClassReviewPictures $pictures) {}

    /**
     * The picture an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The review or the course before it in the path; nothing under its own collection.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?ClassReviewPicture
    {
        $review = $resolvedBefore['classReviewId'] ?? null;
        if ($review instanceof ClassReview) {
            return $this->pictures->find($review, $value);
        }
        $course = $resolvedBefore['courseId'] ?? null;
        if ($course instanceof Course || $course instanceof CourseForAudience) {
            return $this->pictures->findApproved(CourseForAudience::courseOf($course)->id, $value);
        }

        return $resolvedBefore === [] ? $this->pictures->findAlone($value) : null;
    }

    /**
     * None: it joins its record to the one before it, and is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
