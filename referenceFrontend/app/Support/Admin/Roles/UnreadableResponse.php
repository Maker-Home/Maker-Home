<?php

declare(strict_types=1);

namespace App\Support\Admin\Roles;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\UnexpectedAnswer;

/**
 * An answer about people the roles screens could not read, shown as the API's `unexpected` refusal is
 * and never as an error page (docs/design.md API-1, SEC-10): a holding or a holder that came without
 * the person it names whole, which the contract never allows (R129). The reason goes to the log with the
 * refusal's developer message, through the one page that shows a refusal.
 */
final class UnreadableResponse
{
    /**
     * The refusal a page shows for an answer it could not read.
     *
     * @param  UnexpectedAnswer  $failure  What the client found wrong with the answer.
     */
    public static function of(UnexpectedAnswer $failure): Refusal
    {
        return new Refusal(new RefusalError(
            RefusalCode::Unexpected->value,
            'The member system gave an answer this page cannot read. Try again in a minute.',
            'The frontend could not read the answer: '.$failure->getMessage(),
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
