<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionReviews;

use App\Http\Resources\SessionReviews\SessionReviewPicture as SessionReviewPictureResource;
use App\Models\SessionReviews\SessionReview;
use App\Models\SessionReviews\SessionReviewPicture;
use App\Services\SessionReviews\SessionReviewPictures;
use App\Services\SessionReviews\SessionReviewResources;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Approve a picture of a session review for the program's page (docs/design.md EVT-47, POR-8): the Approve of the
 * admin's review page, from the picture's version. From then the program's page, a visitor's and a member's, shows
 * it among the pictures from its sessions. It announces nothing, and a repeat answers the first approval. Approval
 * is withdrawn by removing the picture. The answer is the picture as it now stands, and nothing of the review.
 */
final readonly class ApproveSessionReviewPicture
{
    /**
     * @param  SessionReviewPictures  $pictures  Approves the picture.
     * @param  SessionReviewResources  $resources  The picture's answer.
     */
    public function __construct(
        private SessionReviewPictures $pictures,
        private SessionReviewResources $resources,
    ) {}

    /**
     * Approve it.
     *
     * @param  SessionReview  $sessionReviewId  The review the path names.
     * @param  SessionReviewPicture  $sessionReviewPictureId  The picture of it the path names.
     * @return SessionReviewPictureResource|Refusal A refusal with code `notFound` where the picture was removed meanwhile.
     */
    public function __invoke(SessionReview $sessionReviewId, SessionReviewPicture $sessionReviewPictureId): SessionReviewPictureResource|Refusal
    {
        $approved = $this->pictures->approve($sessionReviewPictureId);

        return $approved === null ? StandardRefusals::notFound() : $this->resources->pictureOf($approved);
    }
}
