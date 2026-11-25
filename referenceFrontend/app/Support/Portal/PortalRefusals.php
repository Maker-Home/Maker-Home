<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;

/**
 * The refusals the portal makes itself, each read as the API's of the same code reads: the signed-in
 * person's record could not be read, so whose page to show is not known; a person named in a path is not
 * among the signed-in person's children, so their page is not offered; and a person named in a path is not
 * on the signed-in person's family account, so their page there is not offered. The last two are refused as
 * the API refuses a record the caller does not reach, 403, in words that never tell whether the person
 * exists (docs/design.md SEC-10).
 */
final class PortalRefusals
{
    /** The words of a person not reached, as the API's refusal at the records reads: never whether they exist. */
    public const string NOT_REACHED = 'You can\'t see that person, or they don\'t exist.';

    /**
     * The token in use, or the person's record, came back in a shape this frontend cannot read.
     */
    public static function unreadable(): Refusal
    {
        return new Refusal(new RefusalError(
            RefusalCode::Unexpected->value,
            'The member system gave a response this page cannot read. Try again in a minute.',
            'The frontend could not read the token in use or the person\'s record, so it does not know whose page to show.',
            [],
            null,
            null,
            null, null, null, null,
            null,
            null,
            null,
            null,
            null,
            null,
        ));
    }

    /**
     * The person named is not one of the signed-in person's children.
     */
    public static function notAChild(): Refusal
    {
        return new Refusal(new RefusalError(
            RefusalCode::PermissionMissing->value,
            self::NOT_REACHED,
            'The person named is not among those the signed-in person is a guardian of.',
            [],
            null,
            null,
            null, null, null, null,
            null,
            null,
            null,
            null,
            null,
            null,
        ));
    }

    /**
     * The person named is not on the signed-in person's family account.
     */
    public static function notOnTheAccount(): Refusal
    {
        return new Refusal(new RefusalError(
            RefusalCode::PermissionMissing->value,
            self::NOT_REACHED,
            'The person named is not among the people of the signed-in person\'s household.',
            [],
            null,
            null,
            null, null, null, null,
            null,
            null,
            null,
            null,
            null,
            null,
        ));
    }
}
