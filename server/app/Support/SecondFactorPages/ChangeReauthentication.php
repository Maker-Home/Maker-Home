<?php

declare(strict_types=1);

namespace App\Support\SecondFactorPages;

use App\Models\SignIn\SignInSession;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;

/**
 * A second factor given on the sign-in pages for one change on the security pages (docs/design.md SEC-59:
 * each time, the page says what is about to be done). A change is named by the address of the form that
 * makes it, which carries the factor's id for a removal, so a factor given to make new recovery codes
 * lets through no other change.
 *
 * Two things are kept in the browser's session, each for the sign-in session they belong to and for a few
 * minutes: the change the person asked for when they were sent to the step, which the step's page names;
 * and, once the factor is given there, the reauthentication for that one change, which the change uses up. Where the
 * browser goes back to is the page the change's form is on, worked out from its address.
 */
final readonly class ChangeReauthentication
{
    /** How long a reauthentication waits for its change, in seconds. */
    public const int LIFE_SECONDS = 300;

    /** How long a change asked for waits for its second factor, in seconds. */
    public const int ASKED_SECONDS = 600;

    /** Where the reauthentication is kept in the browser's session. */
    private const string SESSION_KEY = 'secondFactorPages.changeReauthentication';

    /** Where the change asked for is kept. */
    private const string ASKED_KEY = 'secondFactorPages.changeAsked';

    /** The page of a person's second factors, where its changes' forms are. */
    private const string FACTORS = '/signIn/security/secondFactor';

    /** The security page, where the other changes' forms are. */
    private const string SECURITY = '/signIn/security';

    /**
     * Note the change a person asked for, which the step's page then names, in place of any noted before.
     *
     * @param  Session  $browser  The browser's session on the sign-in pages.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  string  $change  The address of the form that makes the change.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function ask(Session $browser, SignInSession $session, string $change, CarbonImmutable $now): void
    {
        $browser->put(self::ASKED_KEY, ['session' => $session->public_id, 'change' => $change, 'until' => $now->addSeconds(self::ASKED_SECONDS)->getTimestamp()]);
    }

    /**
     * The change asked for in this sign-in session, while it waits; null otherwise.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function asked(Session $browser, SignInSession $session, CarbonImmutable $now): ?string
    {
        $kept = self::read($browser, self::ASKED_KEY, $session, $now);

        return $kept['change'] ?? null;
    }

    /**
     * Keep a reauthentication for one change in a sign-in session, in place of any kept before.
     *
     * @param  Session  $browser  The browser's session on the sign-in pages.
     * @param  SignInSession  $session  The sign-in session the factor was given in.
     * @param  string  $change  The address of the form that makes the change.
     * @param  CarbonImmutable  $now  The time it was given.
     */
    public static function keep(Session $browser, SignInSession $session, string $change, CarbonImmutable $now): void
    {
        $browser->put(self::SESSION_KEY, ['session' => $session->public_id, 'change' => $change, 'until' => $now->addSeconds(self::LIFE_SECONDS)->getTimestamp()]);
    }

    /**
     * Whether a reauthentication for this change is kept in this sign-in session and still in its time, leaving it kept.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The sign-in session the change is made in.
     * @param  string  $change  The address of the form that makes the change.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function kept(Session $browser, SignInSession $session, string $change, CarbonImmutable $now): bool
    {
        return (self::read($browser, self::SESSION_KEY, $session, $now)['change'] ?? null) === $change;
    }

    /**
     * Use up the reauthentication kept for this change: whether one was kept for it, in this sign-in session and in
     * its time. A reauthentication kept for another change stays for that change.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The sign-in session the change is made in.
     * @param  string  $change  The address of the form that makes the change.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function take(Session $browser, SignInSession $session, string $change, CarbonImmutable $now): bool
    {
        if (! self::kept($browser, $session, $change, $now)) {
            return false;
        }
        $browser->forget([self::SESSION_KEY, self::ASKED_KEY]);

        return true;
    }

    /**
     * The page to go back to once the factor is given: the one the change's form is on.
     *
     * @param  string  $change  The address of the form that makes the change.
     */
    public static function returnAddress(string $change): string
    {
        return str_starts_with($change, self::FACTORS.'/') ? self::FACTORS : self::SECURITY;
    }

    /**
     * What a change is, in the words the step's page says it in.
     *
     * @param  string  $change  The address of the form that makes the change.
     */
    public static function describe(string $change): string
    {
        return match (true) {
            $change === self::SECURITY.'/password' => 'Change your password',
            $change === self::SECURITY.'/signInAddress' => 'Change your sign-in address',
            $change === self::FACTORS.'/authenticator' => 'Set up an authenticator app',
            $change === self::FACTORS.'/passkey' => 'Register a passkey or security key',
            $change === self::FACTORS.'/recoveryCodes' => 'Generate new recovery codes in place of the ones you have',
            str_starts_with($change, self::FACTORS.'/authenticators/') => 'Remove the authenticator app you chose',
            str_starts_with($change, self::FACTORS.'/passkeys/') => 'Remove the passkey or security key you chose',
            default => 'Make the change you asked for',
        };
    }

    /**
     * What is kept under a key, when it is for the sign-in session and in its time; null otherwise.
     *
     * @param  Session  $browser  The browser's session.
     * @param  string  $key  Where it is kept.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  CarbonImmutable  $now  The time now.
     * @return ?array{change: string}
     */
    private static function read(Session $browser, string $key, SignInSession $session, CarbonImmutable $now): ?array
    {
        $kept = $browser->get($key);

        return is_array($kept) && ($kept['session'] ?? null) === $session->public_id && is_string($kept['change'] ?? null)
            && is_int($kept['until'] ?? null) && $now->getTimestamp() < $kept['until']
            ? ['change' => $kept['change']]
            : null;
    }
}
