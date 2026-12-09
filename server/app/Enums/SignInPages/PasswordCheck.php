<?php

declare(strict_types=1);

namespace App\Enums\SignInPages;

/**
 * What a password typed on the sign-in pages is (docs/design.md SEC-20, R99): the person's; not the
 * person's, or no person's; or the person's but shorter than the least length their account asks now,
 * which can happen once the least length is raised or a second factor is removed. The third signs
 * nobody in and proves nothing, and is not counted as a wrong password: its holder chooses a new one
 * from an emailed link. A temporary password an admin set is answered as one only to signing in (SEC-69).
 */
enum PasswordCheck: string
{
    /** The person's password, long enough. */
    case Right = 'right';

    /** Not the person's password, or the address named nobody. */
    case Wrong = 'wrong';

    /** The person's password, shorter than their least length now. */
    case TooShort = 'tooShort';

    /**
     * A temporary password an admin set, that still stands, where the caller takes one (SEC-69): it signs
     * nobody in, and leads to the page that sets a new password.
     */
    case Temporary = 'temporary';

    /** Not checked: a wait after wrong passwords for the address runs still (R202). */
    case Held = 'held';
}
