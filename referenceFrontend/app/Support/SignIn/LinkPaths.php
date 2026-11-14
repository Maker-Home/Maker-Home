<?php

declare(strict_types=1);

namespace App\Support\SignIn;

use App\ApiClient\FrontendSignIn;
use App\ApiClient\FrontendSignInState;

/**
 * The frontend's addresses of an emailed link's pages, and the page a sign-in step's answer leads to
 * from them (docs/design.md SEC-20, SEC-32, D199).
 *
 * The pages of this part are named here once. The pages it leads to that other parts of the frontend
 * draw are named as plain paths, which is how the parts meet: the finish of a sign-in, the second
 * factor's step for a link and the sign-in form. Which page comes next is the server's answer read, never
 * a rule of signing in: `signedIn` finishes, `secondFactorNeeded` asks the factor for the link, and
 * `newPasswordNeeded` asks the password.
 */
final class LinkPaths
{
    /** Where an emailed link lands, with its secret in the query once. */
    public const string LANDING = '/signIn/link';

    /** The page a sign-in link leads to: whose it is, and the press. */
    public const string EMAILED_LINK = '/signIn/emailedLink';

    /** The page a reset link leads to: the new password. */
    public const string NEW_PASSWORD = '/signIn/newPassword';

    /** The page that asks for a reset link. */
    public const string RESET = '/signIn/reset';

    /** The page every request for a link is answered with. */
    public const string LINK_SENT = '/signIn/linkSent';

    /** The page of a link that does not work. */
    public const string LINK_NOT_WORKING = '/signIn/linkNotWorking';

    /** Where the sign-in form sends its request for a sign-in link. */
    public const string LINK_REQUEST = '/signIn/linkRequest';

    /** The sign-in form, which another part draws. */
    public const string SIGN_IN = '/signIn';

    /** The finish of a sign-in for a browser the server signed in, which another part does. */
    public const string FINISH = '/signIn/finish';

    /** The second factor's step for an emailed link, which another part draws. */
    public const string SECOND_FACTOR_FOR_LINK = '/signIn/secondFactor?step=link';

    /**
     * The page a sign-in step's answer leads to. A state a newer server may send and this frontend does
     * not know leads back to the sign-in form, where the person starts again.
     *
     * @param  FrontendSignIn  $answer  The answer of pressing a link or setting a password from one.
     */
    public static function after(FrontendSignIn $answer): string
    {
        return match ($answer->state) {
            FrontendSignInState::SignedIn => self::FINISH,
            FrontendSignInState::SecondFactorNeeded => self::SECOND_FACTOR_FOR_LINK,
            FrontendSignInState::NewPasswordNeeded => self::NEW_PASSWORD,
            default => self::SIGN_IN,
        };
    }
}
