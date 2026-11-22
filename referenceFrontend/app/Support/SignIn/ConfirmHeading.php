<?php

declare(strict_types=1);

namespace App\Support\SignIn;

use App\ApiClient\AuthenticationWay;

/**
 * The heading of a page or dialog that asks a person to prove who they are: the second factor step after a
 * password, and the dialog that confirms it is them. It says what the page asks for, from the ways it offers.
 * A recovery code and a link sent by email are fallbacks, so where one main way is offered beside them the
 * heading names that way. Where more than one main way is offered, or none, it reads "Confirm it is you".
 */
final class ConfirmHeading
{
    /** The heading where the page offers more than one main way, or none. */
    public const string ANY_WAY = 'Confirm it is you';

    /**
     * The heading for the ways a page offers.
     *
     * @param  list<AuthenticationWay|string>  $ways  The ways offered, as cases or as the API names them.
     */
    public static function for(array $ways): string
    {
        $known = [];
        foreach ($ways as $way) {
            $case = $way instanceof AuthenticationWay ? $way : AuthenticationWay::tryFrom($way);
            if ($case !== null) {
                $known[] = $case;
            }
        }
        $main = array_values(array_filter(
            $known,
            static fn (AuthenticationWay $way): bool => $way !== AuthenticationWay::RecoveryCode && $way !== AuthenticationWay::EmailedLink,
        ));
        if (count($main) === 1) {
            return match ($main[0]) {
                AuthenticationWay::Password => 'Confirm your password',
                AuthenticationWay::AuthenticatorCode => 'Enter the code from your authenticator app',
                default => 'Use your passkey or security key',
            };
        }
        if ($main === [] && $known === [AuthenticationWay::RecoveryCode]) {
            return 'Enter a recovery code';
        }

        return self::ANY_WAY;
    }
}
