<?php

declare(strict_types=1);

namespace App\Support\Admin\Sessions;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;

/**
 * The one refusal the sessions screens make themselves: the token in use could not be read, so whose
 * sessions to show is not known. It reads as the API's `unexpected` does.
 */
final class SessionRefusals
{
    /**
     * The token in use could not be read.
     */
    public static function unreadable(): Refusal
    {
        return new Refusal(new RefusalError(
            RefusalCode::Unexpected->value,
            'The member system gave an answer this page cannot read. Try again in a minute.',
            'The frontend could not read the token in use, so it does not know whose sessions to show.',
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
