<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ClassReviews;

use App\Http\Resources\ClassReviews\ClassReviewPicture as ClassReviewPictureResource;
use App\Models\ClassReviews\ClassReview;
use App\Models\ClassReviews\ClassReviewPicture;
use App\Services\ClassReviews\ClassReviewPictures;
use App\Services\ClassReviews\ClassReviewResources;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Approve a picture of a class review for the course's page (docs/design.md EVT-47, POR-8): the Approve of the
 * admin's review page, from the picture's version. From then the course's page, a visitor's and a member's, shows
 * it among the pictures from its classes. It announces nothing, and a repeat answers the first approval. Approval
 * is withdrawn by removing the picture. The answer is the picture as it now stands, and nothing of the review.
 */
final readonly class ApproveClassReviewPicture
{
    /**
     * @param  ClassReviewPictures  $pictures  Approves the picture.
     * @param  ClassReviewResources  $resources  The picture's answer.
     */
    public function __construct(
        private ClassReviewPictures $pictures,
        private ClassReviewResources $resources,
    ) {}

    /**
     * Approve it.
     *
     * @param  ClassReview  $classReviewId  The review the path names.
     * @param  ClassReviewPicture  $classReviewPictureId  The picture of it the path names.
     * @return ClassReviewPictureResource|Refusal A refusal with code `notFound` where the picture was removed meanwhile.
     */
    public function __invoke(ClassReview $classReviewId, ClassReviewPicture $classReviewPictureId): ClassReviewPictureResource|Refusal
    {
        $approved = $this->pictures->approve($classReviewPictureId);

        return $approved === null ? StandardRefusals::notFound() : $this->resources->pictureOf($approved);
    }
}
