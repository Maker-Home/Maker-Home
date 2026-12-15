<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\SessionReview;
use App\ApiClient\SessionReviewPicture;

/**
 * The words and the rules of the card Pictures from the class (docs/design.md EVT-47), which the person's page
 * of their review in the portal and the page its link opens share: the title, the person's grant under it, the
 * limit, and when a picture may still be added. The server still decides every press.
 */
final class SessionReviewPictureWords
{
    /** The form's name, as its refusal names it. */
    public const string FORM = 'sessionReviewPicture';

    /** The field of the picture. */
    public const string FILE_FIELD = 'picture';

    /** The card's title. */
    public const string TITLE = 'Pictures from the class';

    /** The card's Add. */
    public const string ADD = 'Add picture';

    /** The title of the page of its own that Add opens with script off. */
    public const string ADD_TITLE = 'Add a picture';

    /** Why Add is drawn disabled once the review holds as many as it takes. */
    public const string AT_MOST = 'Five pictures at most.';

    /** The most pictures a review takes, as the server holds it. */
    public const int MOST = 5;

    /** What the card says where it holds none. */
    public const string NONE = 'No pictures yet.';

    /** What the box that removes a picture says. */
    public const string REMOVE_WORDS = 'It is taken off the website too, if it was shown there.';

    /** The hint under the field of the page of its own. */
    public const string HINT = 'JPEG, PNG or WebP. A large picture is made smaller before it is sent.';

    /**
     * The person's grant, under the card's title, naming the organization (OPS-9).
     *
     * @param  string  $organization  The organization's name, as its setting gives it.
     */
    public static function grant(string $organization): string
    {
        return 'Add pictures you took at the class. By adding one you grant '.$organization.' the right to use it for marketing and promotional purposes in any form. You can remove it at any time.';
    }

    /**
     * Whether the review takes another picture now: it is not closed and holds fewer than five.
     *
     * @param  SessionReview  $review  The review.
     * @param  \DateTimeInterface  $now  Now.
     */
    public static function roomFor(SessionReview $review, \DateTimeInterface $now): bool
    {
        return self::stillOpen($review, $now) && count($review->pictures ?? []) < self::MOST;
    }

    /**
     * Whether the review is still open to pictures, answered or not.
     *
     * @param  SessionReview  $review  The review.
     * @param  \DateTimeInterface  $now  Now.
     */
    public static function stillOpen(SessionReview $review, \DateTimeInterface $now): bool
    {
        return $review->closesAt > $now;
    }

    /**
     * What a screen reader is told of a picture of the card, by its place.
     *
     * @param  int  $place  Its place on the card, from 1.
     */
    public static function alt(int $place): string
    {
        return 'Picture '.$place;
    }

    /**
     * Whether a picture is shown on the program's page.
     *
     * @param  SessionReviewPicture  $picture  The picture.
     */
    public static function approved(SessionReviewPicture $picture): bool
    {
        return $picture->approvedAt !== null;
    }
}
