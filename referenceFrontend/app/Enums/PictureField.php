<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The fields that take a picture, each with the largest picture the API takes for it: its bytes and its
 * longest side in pixels, one limit for every picture. It is the one place in the kit these limits are
 * kept, since no answer of the API gives them. A picture field carries them (`data-mh-picture-bytes`,
 * `data-mh-picture-side`, and `data-mh-picture-reencode` where every picture is drawn again), and public/assets/camera.js makes a chosen picture smaller before it is sent
 * where it is longer than the kit's own longest side or larger in bytes than the field's limit. Every
 * picture field also offers Take a picture where the browser has a camera, by the camera its picture is
 * most often taken with ({@see camera()}). The server still measures what it is sent and refuses in its own words. A document's file and a
 * signature's scan are no picture field: they are sent as they were chosen.
 */
enum PictureField: string
{
    /** A person's photo or private photo. */
    case PersonPhoto = 'personPhoto';

    /** A picture of an item in the store. */
    case ItemPicture = 'itemPicture';

    /** An event's picture. */
    case EventPicture = 'eventPicture';

    /** A course's picture, which every class of it shows as its own. */
    case CoursePicture = 'coursePicture';

    /** A picture of the receipt of a reimbursement request (PAY-74). */
    case ReimbursementReceipt = 'reimbursementReceipt';

    /** A picture the person took at a class, added to their review of it. */
    case ClassReviewPicture = 'classReviewPicture';

    /**
     * The most bytes the API takes for the picture.
     */
    public function mostBytes(): int
    {
        return match ($this) {
            self::PersonPhoto, self::ItemPicture, self::EventPicture, self::CoursePicture => 10_000_000,
            self::ReimbursementReceipt => 5_242_880,
            self::ClassReviewPicture => 2_000_000,
        };
    }

    /**
     * The most pixels the API takes on the picture's longest side.
     */
    public function longestSide(): int
    {
        return match ($this) {
            self::PersonPhoto, self::ItemPicture, self::EventPicture, self::CoursePicture => 8192,
            self::ReimbursementReceipt => 8192,
            self::ClassReviewPicture => 1600,
        };
    }

    /**
     * The camera Take a picture opens where the form names none, as the file field's `capture` names it:
     * `user`, the one on the screen's side, for a person's own photo, and `environment`, the one on the back,
     * for a picture of a thing, a document or a receipt.
     */
    public function camera(): string
    {
        return $this === self::PersonPhoto ? 'user' : 'environment';
    }

    /**
     * Whether every picture chosen in the field is drawn again before it is sent, where the browser can draw
     * it, so none is sent with the metadata its camera wrote (`data-mh-picture-reencode`): a picture bound for
     * the public page, whose metadata may tell where it was taken.
     */
    public function reencodes(): bool
    {
        return $this === self::ClassReviewPicture;
    }
}
