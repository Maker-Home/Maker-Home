<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use Illuminate\Http\RedirectResponse;

/**
 * `GET /sign-in-and-security`: the way from every signed-in layout to the portal's own security pages, where
 * a person changes their password, their sign-in address and their second factors (docs/design.md SEC-2,
 * POR-16, D199). The frontend no longer sends anyone to the server's security page. The address the
 * layouts give stays, so every link to it still leads there.
 */
final readonly class OpenSecurityPage
{
    /** The portal's page that leads to each part of a person's sign-in security. */
    public const string SECURITY_PATH = '/portal/security/sign-in';

    /**
     * Send the browser to the portal's security pages.
     */
    public function __invoke(): RedirectResponse
    {
        return new RedirectResponse(self::SECURITY_PATH, 303);
    }
}
