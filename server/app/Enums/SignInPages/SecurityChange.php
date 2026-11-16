<?php

declare(strict_types=1);

namespace App\Enums\SignInPages;

/**
 * A change a signed-in person makes on the security pages, each asking for a reauthentication each time
 * (docs/design.md SEC-59, API-13): a new password, a new sign-in address, or a change to their second
 * factors. An emailed link of the type {@see LinkType::SecurityReauthentication} allows exactly one of them.
 */
enum SecurityChange: string
{
    /** A new password. */
    case Password = 'password';

    /** A new sign-in address, asked to confirm. */
    case SignInAddress = 'signInAddress';

    /** A second factor set up or removed, or new recovery codes. */
    case SecondFactor = 'secondFactor';

    /**
     * What the link's page says the press allows.
     */
    public function words(): string
    {
        return match ($this) {
            self::Password => 'change your password',
            self::SignInAddress => 'change your sign-in address',
            self::SecondFactor => 'change your second factor',
        };
    }
}
