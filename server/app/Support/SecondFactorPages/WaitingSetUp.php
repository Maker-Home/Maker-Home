<?php

declare(strict_types=1);

namespace App\Support\SecondFactorPages;

use App\Enums\SecondFactor\SecondFactorType;
use App\Models\SignIn\SignInSession;
use App\Support\SecondFactor\NewAuthenticator;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;

/**
 * A second factor being set up in one browser (docs/design.md SEC-2, SEC-59): the reauthentication for the change
 * was given when it began, so what follows needs none, but only in that browser, for that sign-in
 * session, and for a few minutes.
 *
 * An authenticator app's new secret waits here, in the server-side session of the browser that began it
 * and nowhere else, until the person confirms it with a first code; it is then taken out, and no later
 * page can show it. The secret is drawn on the page once: a later load of the page, and the page after a
 * wrong code, show the form for the code alone. A passkey's registration waits as a mark that it may go
 * on.
 *
 * One set-up waits at a time, and each has an id of its own that its page puts in its form. A set-up
 * begun in another tab replaces the one before it, and a form drawn for the one replaced is known by its
 * id and sent back, its answer not checked or counted.
 *
 * A set-up keeps whether the person had a second factor when it began. One begun on the password alone
 * is not confirmed once they have one, set up meanwhile somewhere else: the reauthentication it began with no
 * longer counts for a person who must give their second factor before a change (SEC-59).
 */
final readonly class WaitingSetUp
{
    /** How long a set-up waits, in seconds. */
    public const int LIFE_SECONDS = 600;

    /** What a person is told whose form was drawn for a set-up that a newer one replaced. */
    public const string REPLACED = 'A newer set-up, begun in another tab or window, replaced that one. Continue with this one.';

    /** Where it is kept in the browser's session. */
    private const string SESSION_KEY = 'secondFactorPages.waitingSetUp';

    /**
     * Note that an authenticator app is being set up, with its new secret.
     *
     * @param  Session  $browser  The browser's session on the sign-in pages.
     * @param  SignInSession  $session  The sign-in session it is set up in.
     * @param  NewAuthenticator  $authenticator  The secret and the address an app reads it from.
     * @param  bool  $hadSecondFactor  Whether the person had a second factor set up as it began.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function authenticator(Session $browser, SignInSession $session, NewAuthenticator $authenticator, bool $hadSecondFactor, CarbonImmutable $now): void
    {
        $browser->put(self::SESSION_KEY, [
            'type' => SecondFactorType::AuthenticatorCode->value,
            'id' => self::newId(),
            'session' => $session->public_id,
            'until' => $now->addSeconds(self::LIFE_SECONDS)->getTimestamp(),
            'had' => $hadSecondFactor,
            'shown' => false,
            'secret' => $authenticator->secret,
            'address' => $authenticator->setUpAddress,
        ]);
    }

    /**
     * Note that a passkey or security key is being registered.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The sign-in session it is registered in.
     * @param  bool  $hadSecondFactor  Whether the person had a second factor set up as it began.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function passkey(Session $browser, SignInSession $session, bool $hadSecondFactor, CarbonImmutable $now): void
    {
        $browser->put(self::SESSION_KEY, [
            'type' => SecondFactorType::PasskeyOrSecurityKey->value,
            'id' => self::newId(),
            'session' => $session->public_id,
            'until' => $now->addSeconds(self::LIFE_SECONDS)->getTimestamp(),
            'had' => $hadSecondFactor,
        ]);
    }

    /**
     * Whether the set-up waiting in this browser and sign-in session, of either type, began while the
     * person had no second factor; false when none waits. A note that does not say counts as begun
     * without one, so it is never confirmed past the person's second factor.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function begunWithoutSecondFactor(Session $browser, SignInSession $session, CarbonImmutable $now): bool
    {
        $kept = self::kept($browser, $session, $now, null);

        return $kept !== null && ($kept['had'] ?? false) !== true;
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
        $kept = self::kept($browser, $session, $now, SecondFactorType::AuthenticatorCode);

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
        return self::kept($browser, $session, $now, SecondFactorType::PasskeyOrSecurityKey) !== null;
    }

    /**
     * The id of the set-up waiting in this browser and sign-in session, of either type; null when none
     * waits or its time is past.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function idOf(Session $browser, SignInSession $session, CarbonImmutable $now): ?string
    {
        $kept = self::kept($browser, $session, $now, null);

        return is_string($kept['id'] ?? null) ? $kept['id'] : null;
    }

    /**
     * Where a set-up form drawn for another set-up than the one waiting goes: the page of the one that
     * waits, or the factors page when none waits; null when the form's set-up is the one waiting.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  string  $setUpId  The set-up the form was drawn for.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function otherThan(Session $browser, SignInSession $session, string $setUpId, CarbonImmutable $now): ?string
    {
        $kept = self::kept($browser, $session, $now, null);
        if ($kept === null || ! is_string($kept['id'] ?? null)) {
            return SecondFactorPagesAddresses::FACTORS;
        }
        if (hash_equals($kept['id'], $setUpId)) {
            return null;
        }

        return ($kept['type'] ?? null) === SecondFactorType::AuthenticatorCode->value ? SecondFactorPagesAddresses::AUTHENTICATOR : SecondFactorPagesAddresses::PASSKEY;
    }

    /**
     * Mark the waiting app's secret as drawn, and say whether it had been drawn before: it is drawn once.
     *
     * @param  Session  $browser  The browser's session.
     */
    public static function drawSecretOnce(Session $browser): bool
    {
        $kept = $browser->get(self::SESSION_KEY);
        if (! is_array($kept)) {
            return false;
        }
        $first = ($kept['shown'] ?? true) === false;
        $browser->put(self::SESSION_KEY, ['shown' => true] + $kept);

        return $first;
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
     * What waits, when it is of the type, for the session, and in its time; anything else is forgotten.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  CarbonImmutable  $now  The time now.
     * @param  ?SecondFactorType  $type  The type asked about; null for either.
     * @return ?array<array-key, mixed>
     */
    private static function kept(Session $browser, SignInSession $session, CarbonImmutable $now, ?SecondFactorType $type): ?array
    {
        $kept = $browser->get(self::SESSION_KEY);
        if (! is_array($kept) || ($kept['session'] ?? null) !== $session->public_id || ! is_int($kept['until'] ?? null) || $now->getTimestamp() >= $kept['until']) {
            self::forget($browser);

            return null;
        }

        return $type === null || ($kept['type'] ?? null) === $type->value ? $kept : null;
    }

    /**
     * A new set-up's id.
     */
    private static function newId(): string
    {
        return bin2hex(random_bytes(16));
    }
}
