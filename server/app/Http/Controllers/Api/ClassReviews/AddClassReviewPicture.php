<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ClassReviews;

use App\Http\Requests\ClassReviews\AddClassReviewPictureRequest;
use App\Http\Resources\ClassReviews\ClassReviewPicture;
use App\Models\ClassReviews\ClassReview;
use App\Services\ClassReviews\ClassReviewPictures;
use App\Support\Files\FileRefused;
use App\Support\Files\PictureAddresses;
use App\Support\Refusal;

/**
 * Add a picture the person took at the class to their review (docs/design.md EVT-47, SEC-17): the Add picture
 * of the review's page, in the portal while the review is open, answered or not, and through the link its
 * notice carries until it is sent. A review takes five at most. Its type is read from its bytes, whatever it is
 * said to be, and its width and height from its own header; it is never decoded. Adding it lets the
 * organization use it for marketing and promotional purposes in any form once an admin approves it.
 */
final readonly class AddClassReviewPicture
{
    /**
     * @param  ClassReviewPictures  $pictures  Keeps the picture.
     * @param  PictureAddresses  $addresses  The URL of the picture's read.
     */
    public function __construct(private ClassReviewPictures $pictures, private PictureAddresses $addresses) {}

    /**
     * Add it.
     *
     * @param  AddClassReviewPictureRequest  $request  The picture.
     * @param  ClassReview  $classReviewId  The review the path names.
     * @return ClassReviewPicture|Refusal A refusal with code `fileRefused` for a picture of a type not taken, too
     *                                    large, too wide or tall, or empty; `classReviewPictureLimitReached` where
     *                                    the review has five pictures; `reviewClosed` where it has closed;
     *                                    `requestTooLarge` for a body past what one request may carry;
     *                                    `unavailable` when no file can be kept now, or when fewer bytes arrived
     *                                    than the call stated.
     */
    public function __invoke(AddClassReviewPictureRequest $request, ClassReview $classReviewId): ClassReviewPicture|Refusal
    {
        $sent = $request->sentFile($this->pictures->largestBytes());
        if ($sent instanceof Refusal) {
            return $sent;
        }
        $kept = $this->pictures->add($classReviewId, $sent);
        if ($kept instanceof FileRefused) {
            return $kept->refusal();
        }

        return $kept instanceof Refusal ? $kept : ClassReviewPicture::of($kept[0], $this->addresses->ofClassReviewPicture($kept[0]->publicId()));
    }
}
