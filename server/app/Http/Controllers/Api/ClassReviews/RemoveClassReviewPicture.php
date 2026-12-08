<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ClassReviews;

use App\Models\ClassReviews\ClassReview;
use App\Models\ClassReviews\ClassReviewPicture;
use App\Services\ClassReviews\ClassReviewPictures;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Remove a picture of a class review (docs/design.md EVT-47): its file, then its record, approved or not, so it
 * leaves the course's page at once. The review's own person removes theirs at any time from their registration's
 * page, the link its notice carries while the review is open and unsent, and an admin who removes pictures any
 * picture from the review's page.
 */
final readonly class RemoveClassReviewPicture
{
    /**
     * @param  ClassReviewPictures  $pictures  Removes the picture.
     */
    public function __construct(private ClassReviewPictures $pictures) {}

    /**
     * Remove it.
     *
     * @param  ClassReview  $classReviewId  The review the path names.
     * @param  ClassReviewPicture  $classReviewPictureId  The picture of it the path names.
     * @return Refusal|null A refusal with code `notFound` where it was removed meanwhile.
     */
    public function __invoke(ClassReview $classReviewId, ClassReviewPicture $classReviewPictureId): ?Refusal
    {
        return $this->pictures->remove($classReviewId, $classReviewPictureId) ? null : StandardRefusals::notFound();
    }
}
