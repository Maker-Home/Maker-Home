<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The fields that take a picture, each with the largest picture the API takes for it: its bytes and its
 * longest side in pixels, one limit for every picture. It is the one place in the kit these limits are
 * kept, since no answer of the API gives them. A picture field carries them (`data-mh-picture-bytes`,
 * `data-mh-picture-side`), and public/assets/camera.js makes a chosen picture smaller before it is sent
 * where it is longer than the kit's own longest side or larger in bytes than the field's limit. The
 * server still measures what it is sent and refuses in its own words. A document's file and a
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

    /** A picture of the receipt of a reimbursement request (INS-9). */
    case ReimbursementReceipt = 'reimbursementReceipt';

    /**
     * The most bytes the API takes for the picture.
     */
    public function mostBytes(): int
    {
        return match ($this) {
            self::PersonPhoto, self::ItemPicture, self::EventPicture, self::CoursePicture => 10_000_000,
            self::ReimbursementReceipt => 5_242_880,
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
        };
    }
}
