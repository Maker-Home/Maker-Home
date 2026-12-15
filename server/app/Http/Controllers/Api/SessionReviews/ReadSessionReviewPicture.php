<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionReviews;

use App\Models\SessionReviews\SessionReviewPicture;
use App\Services\SessionReviews\SessionReviewPictures;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;

/**
 * Read a picture of a session review, as the file (docs/design.md EVT-47, SEC-17, SEC-62): the thumbnail of the
 * review's page for its own person and the link its notice carries, of the admin's review page, and of the
 * instructor's program page, where it stands with its session apart from any review's words. Approved or not. It is
 * read under its own collection, so its address names no review and a picture tells nothing of which review it
 * came with. Its bytes never change under its id.
 */
final readonly class ReadSessionReviewPicture
{
    /**
     * @param  SessionReviewPictures  $pictures  Gives the picture.
     */
    public function __construct(private SessionReviewPictures $pictures) {}

    /**
     * The picture.
     *
     * @param  SessionReviewPicture  $sessionReviewPictureId  The picture the path names.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where the picture's file is gone;
     *                                    `unavailable` when it cannot be given now.
     */
    public function __invoke(SessionReviewPicture $sessionReviewPictureId): StoredFileDownload|Refusal
    {
        return $this->pictures->download($sessionReviewPictureId);
    }
}
