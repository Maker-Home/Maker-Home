<?php

declare(strict_types=1);

namespace App\Http\Middleware\SignInPages;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;

/**
 * Laravel's own forgery check on the sign-in pages (docs/design.md SEC-18, D176).
 *
 * A request that changes something passes when the browser itself marks it as coming from the same
 * origin, or when it carries the secret tied to the browser's session; coming from the same site is
 * never enough (Laravel's default, left as it is). It sends no cookie of its own, so the browser
 * session's cookie is the one cookie the pages set, and every form carries the secret in its `_token`
 * field instead. Laravel leaves the check out under its own test tools; a test that proves it
 * extends this session to make it there too.
 */
class PreventForgery extends PreventRequestForgery
{
    /**
     * Never send Laravel's `XSRF-TOKEN` cookie.
     */
    #[\Override]
    public function shouldAddXsrfTokenCookie(): bool
    {
        return false;
    }
}
