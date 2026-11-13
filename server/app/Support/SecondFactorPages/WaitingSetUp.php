<?php

declare(strict_types=1);

namespace App\Support\SecondFactorPages;

use App\Enums\SecondFactor\SecondFactorKind;
use App\Models\SignIn\SignInSession;
use App\Support\SecondFactor\NewAuthenticator;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;

/**
 * A second factor being set up in one browser (docs/design.md SEC-2, SEC-59): the proof for the change
 * was given when it began, so what follows needs none, but only in that browser, for that sign-in
 * session, and for a few minutes.
 *
 * An authenticator app's new secret waits here, in the server-side session of the browser that began it
 * and nowhere else, until the person confirms it with a first code; it is then taken out, and no later
 * page can show it. A passkey's registration waits as a mark that it may go on.
 */
final readonly class WaitingSetUp
{
    /** How long a set-up waits, in seconds. */
    public const int LIFE_SECONDS = 600;

    /** Where it is kept in the browser's session. */
    private const string SESSION_KEY = 'secondFactorPages.waitingSetUp';

    /**
     * Note that an authenticator app is being set up, with its new secret.
     *
     * @param  Session  $browser  The browser's session on the sign-in pages.
     * @param  SignInSession  $session  The sign-in session it is set up in.
     * @param  NewAuthenticator  $authenticator  The secret and the address an app reads it from.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function authenticator(Session $browser, SignInSession $session, NewAuthenticator $authenticator, CarbonImmutable $now): void
    {
        $browser->put(self::SESSION_KEY, [
            'kind' => SecondFactorKind::AuthenticatorCode->value,
            'session' => $session->public_id,
            'until' => $now->addSeconds(self::LIFE_SECONDS)->getTimestamp(),
            'secret' => $authenticator->secret,
            'address' => $authenticator->setUpAddress,
        ]);
    }

    /**
     * Note that a passkey or security key is being registered.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The sign-in session it is registered in.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function passkey(Session $browser, SignInSession $session, CarbonImmutable $now): void
    {
        $browser->put(self::SESSION_KEY, [
            'kind' => SecondFactorKind::PasskeyOrSecurityKey->value,
            'session' => $session->public_id,
            'until' => $now->addSeconds(self::LIFE_SECONDS)->getTimestamp(),
        ]);
    }

    /**
     * The authenticator app waiting to be confirmed in this browser and sign-in session; null when none
     * waits or its time is past.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function authenticatorOf(Session $browser, SignInSession $session, CarbonImmutable $now): ?NewAuthenticator
    {
        $kept = self::kept($browser, $session, $now, SecondFactorKind::AuthenticatorCode);

        return $kept !== null && is_string($kept['secret'] ?? null) && is_string($kept['address'] ?? null)
            ? new NewAuthenticator($kept['secret'], $kept['address'])
            : null;
    }

    /**
     * Whether a passkey's registration waits in this browser and sign-in session.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function passkeyWaits(Session $browser, SignInSession $session, CarbonImmutable $now): bool
    {
        return self::kept($browser, $session, $now, SecondFactorKind::PasskeyOrSecurityKey) !== null;
    }

    /**
     * Take whatever waits out of the browser's session.
     *
     * @param  Session  $browser  The browser's session.
     */
    public static function forget(Session $browser): void
    {
        $browser->forget(self::SESSION_KEY);
    }

    /**
     * What waits, when it is of the kind, for the session, and in its time; anything else is forgotten.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  CarbonImmutable  $now  The time now.
     * @param  SecondFactorKind  $kind  The kind asked about.
     * @return ?array<array-key, mixed>
     */
    private static function kept(Session $browser, SignInSession $session, CarbonImmutable $now, SecondFactorKind $kind): ?array
    {
        $kept = $browser->get(self::SESSION_KEY);
        if (! is_array($kept) || ($kept['session'] ?? null) !== $session->public_id || ! is_int($kept['until'] ?? null) || $now->getTimestamp() >= $kept['until']) {
            self::forget($browser);

            return null;
        }

        return ($kept['kind'] ?? null) === $kind->value ? $kept : null;
    }
}
