<?php

declare(strict_types=1);

namespace App\Enums\SignIn;

use App\Support\SignIn\SignInSessionTypes;

/**
 * What a sign-in session is (docs/design.md SEC-21, API-18, API-19, API-20, D167, R56): a browser signed
 * in at the sign-in pages, or a record of the same type for a token that was issued and not signed in
 * for, where no factor is ever proven. What each type's tokens carry, how long a session of it lives and
 * whether it is listed as where its person is signed in are its rule in {@see SignInSessionTypes}.
 */
enum SignInSessionType: string
{
    /** A browser signed in at the sign-in pages, holding a client's tokens through it. */
    case Browser = 'browser';

    /** A personal token a member made for their own scripts (API-18). */
    case PersonalToken = 'personalToken';

    /**
     * A single-purpose link exchanged for a token of its type's scope (API-19, SEC-32), for its person
     * or, where it went to an address that belongs to no person on record, for that address (R56).
     */
    case Link = 'link';

    /** A hand-over: a person filling in their own forms on an admin's screen (API-20, SEC-33). */
    case HandOver = 'handOver';
}
