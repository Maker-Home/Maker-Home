<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionReviews;

use App\Http\Requests\SessionReviews\AddSessionReviewPictureRequest;
use App\Http\Resources\SessionReviews\SessionReviewPicture;
use App\Models\SessionReviews\SessionReview;
use App\Services\SessionReviews\SessionReviewPictures;
use App\Support\Files\FileRefused;
use App\Support\Files\PictureUrls;
use App\Support\Refusal;

/**
 * Add a picture the person took at the session to their review (docs/design.md EVT-47, SEC-17): the Add picture
 * of the review's page, in the portal while the review is open, answered or not, and through the link its
 * notice carries until it is sent. A review takes five at most. Its type is read from its bytes, whatever it is
 * said to be, and its width and height from its own header; it is never decoded. Adding it lets the
 * organization use it for marketing and promotional purposes in any form once an admin approves it.
 */
final readonly class AddSessionReviewPicture
{
    /**
     * @param  SessionReviewPictures  $pictures  Keeps the picture.
     * @param  PictureUrls  $addresses  The URL of the picture's read.
     */
    public function __construct(private SessionReviewPictures $pictures, private PictureUrls $addresses) {}

    /**
     * Add it.
     *
     * @param  AddSessionReviewPictureRequest  $request  The picture.
     * @param  SessionReview  $sessionReviewId  The review the path names.
     * @return SessionReviewPicture|Refusal A refusal with code `fileRefused` for a picture of a type not taken, too
     *                                      large, too wide or tall, or empty; `reviewPictureLimitReached` where
     *                                      the review has five pictures; `reviewClosed` where it has closed;
     *                                      `requestTooLarge` for a body past what one request may carry;
     *                                      `unavailable` when no file can be kept now, or when fewer bytes arrived
     *                                      than the call stated.
     */
    public function __invoke(AddSessionReviewPictureRequest $request, SessionReview $sessionReviewId): SessionReviewPicture|Refusal
    {
        $sent = $request->sentFile($this->pictures->largestBytes());
        if ($sent instanceof Refusal) {
            return $sent;
        }
        $kept = $this->pictures->add($sessionReviewId, $sent);
        if ($kept instanceof FileRefused) {
            return $kept->refusal();
        }

        return $kept instanceof Refusal ? $kept : SessionReviewPicture::of($kept[0], $this->addresses->ofSessionReviewPicture($kept[0]->publicId()));
    }
}
