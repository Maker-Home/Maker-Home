<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionReviews;

use App\Models\SessionReviews\SessionReview;
use App\Models\SessionReviews\SessionReviewPicture;
use App\Services\SessionReviews\SessionReviewPictures;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Remove a picture of a session review (docs/design.md EVT-47): its file, then its record, approved or not, so it
 * leaves the program's page at once. The review's own person removes theirs at any time from their registration's
 * page, the link its notice carries while the review is open and unsent, and an admin who removes pictures any
 * picture from the review's page.
 */
final readonly class RemoveSessionReviewPicture
{
    /**
     * @param  SessionReviewPictures  $pictures  Removes the picture.
     */
    public function __construct(private SessionReviewPictures $pictures) {}

    /**
     * Remove it.
     *
     * @param  SessionReview  $sessionReviewId  The review the path names.
     * @param  SessionReviewPicture  $sessionReviewPictureId  The picture of it the path names.
     * @return Refusal|null A refusal with code `notFound` where it was removed meanwhile.
     */
    public function __invoke(SessionReview $sessionReviewId, SessionReviewPicture $sessionReviewPictureId): ?Refusal
    {
        return $this->pictures->remove($sessionReviewId, $sessionReviewPictureId) ? null : StandardRefusals::notFound();
    }
}
