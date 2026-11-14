<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Why a step of the sign-in round trip was refused (docs/design.md API-14). Each case carries the
 * sentence a person is shown; what the server said is logged, never shown.
 */
enum SignInRefusal: string
{
    /** The browser came back with no sign-in started in this session, or one already finished. */
    case NothingPending = 'nothingPending';

    /** The state that came back is not the one sent: the answer belongs to another request. */
    case StateMismatch = 'stateMismatch';

    /** The server sent the browser back with an error, or with no code. */
    case NotSignedIn = 'notSignedIn';

    /** The token address refused the code or the renewal value. */
    case Refused = 'refused';

    /** The token address is over its limit for this browser's address: wait, and nothing has ended. */
    case OverLimit = 'overLimit';

    /** The token address could not be reached or answered something that is not a token. */
    case Unavailable = 'unavailable';

    /**
     * The sentence shown to the person.
     */
    public function message(): string
    {
        return match ($this) {
            self::NothingPending, self::StateMismatch => 'That sign-in had already ended or was started elsewhere. Sign in again.',
            self::NotSignedIn => 'You were not signed in. Sign in again.',
            self::Refused => 'Your sign-in has ended. Sign in again.',
            self::OverLimit => 'Too many sign-ins came from your connection just now. Wait a minute, then sign in again.',
            self::Unavailable => 'The member system could not finish signing you in just now. Try again in a minute.',
        };
    }
}
