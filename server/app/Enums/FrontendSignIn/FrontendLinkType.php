<?php

declare(strict_types=1);

namespace App\Enums\FrontendSignIn;

/**
 * What a link asked for through a first-party frontend does (docs/design.md SEC-20, SEC-32): the `type` a
 * request for a link names, and the `type` of a link that was opened. Each works once, in the browser it
 * was asked for.
 */
enum FrontendLinkType: string
{
    /** Signs in the browser that presses it. */
    case SignIn = 'signIn';

    /** Sets a new password, after the person forgot the one they had. */
    case PasswordReset = 'passwordReset';
}
