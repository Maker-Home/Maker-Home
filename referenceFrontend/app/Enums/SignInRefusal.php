<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Why a sign-in could not be finished here, or a person's token could not be had (docs/design.md
 * API-14, API-15, D199). Each case carries the sentence a person is shown; what the server said is
 * logged, never shown. A refusal the server words for the person, such as a password that does not go
 * with the address, is not one of these: the form shows the server's own words.
 */
enum SignInRefusal: string
{
    /** The browser is not signed in at the server: nothing is there to finish, and the form is shown. */
    case NotSignedIn = 'notSignedIn';

    /** The token address refused the code or the renewal value. */
    case Refused = 'refused';

    /** The server is over its limit for this browser's address: wait, and nothing has ended. */
    case OverLimit = 'overLimit';

    /** The server could not be reached or answered something that is not what was asked. */
    case Unavailable = 'unavailable';

    /** The server's answer to a password was lost: whatever it did, this browser is not signed in to it, so the person signs in again. */
    case AnswerLost = 'answerLost';

    /** The frontend's own key may not pass a sign-in on (`permissionMissing`): nobody can sign in here until it is replaced. */
    case KeyMayNotSignIn = 'keyMayNotSignIn';

    /**
     * The sentence shown to the person.
     */
    public function message(): string
    {
        return match ($this) {
            self::NotSignedIn => 'You are not signed in. Sign in again.',
            self::Refused => 'Your sign-in has ended. Sign in again.',
            self::OverLimit => 'Too many sign-ins came from your connection just now. Wait a minute, then sign in again.',
            self::Unavailable => 'The member system could not finish signing you in just now. Try again in a minute.',
            self::AnswerLost => 'The member system did not answer your sign-in, so you are not signed in. Sign in again.',
            self::KeyMayNotSignIn => 'This site cannot sign anyone in just now, because the member system does not let it pass a sign-in on. Tell whoever runs this site.',
        };
    }
}
