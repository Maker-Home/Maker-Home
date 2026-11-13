<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;

/**
 * Laravel's own forgery check (docs/design.md SEC-18, D176), as the frontend sets it.
 *
 * A state-changing request passes when the browser itself marks it as coming from the same origin, or
 * when it carries the secret tied to the browser's session; coming from the same site is never enough
 * (Laravel's default, which bootstrap/app.php leaves alone). It sends no cookie of its own, so the
 * session's cookie is the one cookie the frontend sets, and every form carries the secret in its
 * `_token` field instead.
 */
final class PreventForgery extends PreventRequestForgery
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
