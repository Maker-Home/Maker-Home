<?php

declare(strict_types=1);

namespace App\Http\Middleware\SignInPages;

use App\Enums\Catalogue\RateLimitClass;
use App\Http\Middleware\RateLimit;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * The layer every sign-in page passes through, in this order, the one list both route files of the
 * pages name (docs/design.md API-13, SEC-7, SEC-18, SEC-55): the pages' own headers; every refusal or
 * failure answered as a page; a limit by source, of the public reading class, before a browser session
 * is opened, so no source can fill the sessions table by opening pages; the browser's session, which
 * keeps no link's secret; the form errors shared with the view; Laravel's forgery check; and who acts.
 */
final readonly class SignInPagesGroup
{
    /** The middleware, in order. */
    public const array MIDDLEWARE = [
        PageHeaders::class,
        AnswerAsPage::class,
        RateLimit::class.':'.RateLimitClass::PublicReading->value,
        StartPagesSession::class,
        ShareErrorsFromSession::class,
        PreventForgery::class,
        ActOnSignInPage::class,
    ];
}
