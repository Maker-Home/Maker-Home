<?php

declare(strict_types=1);

namespace App\Enums\SignInPages;

use App\Support\SignInPages\SignInPagesSettings;

/**
 * What an emailed or printed link of the sign-in pages does (docs/design.md SEC-20, SEC-32, MEM-21,
 * SEC-59, OPS-31): sign in; set a first password; set a new password after a reset; give a fresh proof;
 * or confirm a new sign-in address. Each works once, lives the time of its own setting, and opens a
 * page that says what is about to happen and acts only when it is pressed.
 */
enum LinkKind: string
{
    /** Signs in the browser that opens it. */
    case SignIn = 'signIn';

    /** Sets a first password, from the link the command line prints or a joining sends (OPS-31, MEM-4). */
    case SetUp = 'setUp';

    /** Sets a new password after a reset was asked for. */
    case Reset = 'reset';

    /** Gives a fresh proof asked for one operation (SEC-59). */
    case FreshProof = 'freshProof';

    /** Confirms a new sign-in address from that address (MEM-21). */
    case SignInAddress = 'signInAddress';

    /**
     * The setting that holds how many seconds a link of this kind lives.
     */
    public function lifetimeSetting(): string
    {
        return match ($this) {
            self::SignIn => SignInPagesSettings::SIGN_IN_LINK_SECONDS,
            self::SetUp => SignInPagesSettings::SET_UP_LINK_SECONDS,
            self::Reset => SignInPagesSettings::RESET_LINK_SECONDS,
            self::FreshProof => SignInPagesSettings::FRESH_PROOF_LINK_SECONDS,
            self::SignInAddress => SignInPagesSettings::SIGN_IN_ADDRESS_LINK_SECONDS,
        };
    }
}
