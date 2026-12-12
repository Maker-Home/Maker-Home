<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;

/**
 * The refusals the pages of a member's own choices make themselves, each read as the API's of the same
 * code reads (docs/design.md NTF-3, MEM-13): a type of notice the person's list does not hold, a photo
 * form sent with no picture in it, and a link's page opened in a browser that holds no token for it.
 */
final class ChoicesRefusals
{
    /** What the photo form says where no picture was chosen. */
    public const string NO_PHOTO = 'Choose a picture to use as your photo.';

    /**
     * The person's list of notices holds none of the key named.
     */
    public static function noSuchNotice(): Refusal
    {
        return self::made(RefusalCode::NotFound, 'There is no such notification among yours.', 'The person\'s list of notification preferences holds no notification of the key named.');
    }

    /**
     * The photo form was sent with no picture in it, or with one that did not arrive whole.
     *
     * @param  string  $message  What the person reads: {@see NO_PHOTO}, or that the picture did not arrive.
     */
    public static function noPhoto(string $message = self::NO_PHOTO): Refusal
    {
        return self::made(RefusalCode::InvalidArgument, $message, 'The photo form carried no file that was uploaded whole.');
    }

    /**
     * A refusal with the frontend's own sentences.
     *
     * @param  RefusalCode  $code  Its code.
     * @param  string  $message  What the person reads.
     * @param  string  $developerMessage  What the log says.
     */
    private static function made(RefusalCode $code, string $message, string $developerMessage): Refusal
    {
        return new Refusal(new RefusalError($code->value, $message, $developerMessage, [], null, null, null, null, null, null, null, null, null, null, null, null));
    }
}
