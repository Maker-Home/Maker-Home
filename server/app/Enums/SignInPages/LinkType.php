<?php

declare(strict_types=1);

namespace App\Enums\SignInPages;

use App\Support\SignInPages\SignInPagesSettings;

/**
 * What an emailed or printed link of the sign-in pages does (docs/design.md SEC-20, SEC-32, MEM-21,
 * SEC-59, SEC-69, OPS-31, R95): sign in; set a first password; set a new password after a reset, or after a
 * sign-in with a temporary password; give a reauthentication; allow one change on the security page; confirm a new sign-in address; undo a person's own
 * change of it from the old address; or confirm an address a person's messages go to. Each works once, lives the time of its own setting, and
 * opens a page that says what is about to happen and acts only when it is pressed.
 */
enum LinkType: string
{
    /** Signs in the browser that opens it. */
    case SignIn = 'signIn';

    /** Sets a first password, from the link the command line prints or a joining sends (OPS-31, MEM-4). */
    case SetUp = 'setUp';

    /** Sets a new password after a reset was asked for. */
    case Reset = 'reset';

    /**
     * Sets a new password after a sign-in with a temporary password an admin set (SEC-69): made and opened
     * in the browser that signed in, its secret kept nowhere and sent nowhere.
     */
    case TemporaryPassword = 'temporaryPassword';

    /** Gives a reauthentication asked for one operation (SEC-59). */
    case Reauthentication = 'reauthentication';

    /** Confirms a new sign-in address from that address (MEM-21). */
    case SignInAddress = 'signInAddress';

    /** Allows one change on the security page, in the browser of the sign-in session that asked (SEC-59). */
    case SecurityReauthentication = 'securityReauthentication';

    /** Undoes a person's own change of their sign-in address, from the address it replaced (MEM-21, R95). */
    case UndoSignInAddress = 'undoSignInAddress';

    /** Confirms an address a person's messages go to, typed here, from that address (SEC-14, R80). */
    case MessageAddress = 'messageAddress';

    /** The types whose press sets a password. */
    public const array SETS_PASSWORD = [self::SetUp, self::Reset, self::TemporaryPassword];

    /**
     * The setting that holds how many seconds a link of this type lives.
     */
    public function lifetimeSetting(): string
    {
        return match ($this) {
            self::SignIn => SignInPagesSettings::SIGN_IN_LINK_SECONDS,
            self::SetUp => SignInPagesSettings::SET_UP_LINK_SECONDS,
            self::Reset, self::TemporaryPassword => SignInPagesSettings::RESET_LINK_SECONDS,
            self::Reauthentication => SignInPagesSettings::REAUTHENTICATION_LINK_SECONDS,
            self::SignInAddress => SignInPagesSettings::SIGN_IN_ADDRESS_LINK_SECONDS,
            self::SecurityReauthentication => SignInPagesSettings::REAUTHENTICATION_LINK_SECONDS,
            self::UndoSignInAddress => SignInPagesSettings::SIGN_IN_ADDRESS_UNDO_SECONDS,
            self::MessageAddress => SignInPagesSettings::MESSAGE_ADDRESS_LINK_SECONDS,
        };
    }

    /**
     * Whether a press of a link of this type signs a browser in, or leads it to the step that does: a
     * second press of it is then answered by signing the browser in to the same session (R96).
     */
    public function signsIn(): bool
    {
        return in_array($this, [self::SignIn, self::SetUp, self::Reset, self::TemporaryPassword], true);
    }

    /**
     * Whether a press of a link of this type sets a password: a set-up link, a reset link, or the link of
     * a sign-in with a temporary password.
     */
    public function setsPassword(): bool
    {
        return in_array($this, self::SETS_PASSWORD, true);
    }
}
