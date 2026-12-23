<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use Illuminate\Http\RedirectResponse;

/**
 * `GET /sign-in-and-security`: the one address every signed-in layout links to for a person's sign-in
 * security, which sends the browser to the portal's own security pages, where a person changes their
 * password, their sign-in address and their second factors (SEC-2, POR-16, API-13).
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
