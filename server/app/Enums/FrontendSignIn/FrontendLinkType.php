<?php

declare(strict_types=1);

namespace App\Enums\FrontendSignIn;

/**
 * What a link of the sign-in pages that lands on a first-party frontend does (docs/design.md API-13,
 * SEC-14, SEC-20, SEC-32, MEM-4, MEM-21, OPS-31): the `type` of a link that was opened, and, of the first
 * two, the `type` a request for a link names. Each works once.
 */
enum FrontendLinkType: string
{
    /** Signs in the browser that presses it. */
    case SignIn = 'signIn';

    /** Sets a new password, after the person forgot the one they had. */
    case PasswordReset = 'passwordReset';

    /** Sets a first password, for a person given a sign-in on joining or from the command line, and signs them in. */
    case SetUp = 'setUp';

    /** Confirms a new sign-in address, from that address. Signs nobody in. */
    case SignInAddress = 'signInAddress';

    /** Puts back the sign-in address a person's own change replaced, and signs them out everywhere. Signs nobody in. */
    case UndoSignInAddress = 'undoSignInAddress';

    /** Confirms an address typed for a person's messages. Signs nobody in. */
    case MessageAddress = 'messageAddress';

    /**
     * The types a frontend may ask for.
     *
     * @return list<self>
     */
    public static function asked(): array
    {
        return [self::SignIn, self::PasswordReset];
    }
}
