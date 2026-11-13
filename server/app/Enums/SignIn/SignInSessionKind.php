<?php

declare(strict_types=1);

namespace App\Enums\SignIn;

/**
 * What a sign-in session is (docs/design.md SEC-21, API-18, D167): a browser signed in at the server's
 * sign-in pages, or a personal token, which names a session of its own where no factor is ever proven.
 */
enum SignInSessionKind: string
{
    /** A browser signed in at the sign-in pages, holding a client's tokens through it. */
    case Browser = 'browser';

    /** A personal token a member made for their own scripts (API-18). */
    case PersonalToken = 'personalToken';
}
