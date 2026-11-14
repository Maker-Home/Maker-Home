<?php

declare(strict_types=1);

namespace App\Support\SecondFactorPages;

use App\Models\SignIn\SignInSession;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;

/**
 * Where a person who holds a role and has no second factor goes once they set up their first one
 * (docs/design.md SEC-2, R227, API-14): the sign-in pages' address they were on their way to when a sign-in
 * led them to set one up, such as the authorization address with a client's state. It is kept in the
 * browser's session for the sign-in session that sign-in started and for as long as a set-up waits, and
 * the time starts again when a set-up begins and when one is confirmed, as {@see AgainReturn} keeps its
 * own. It leads only from the recovery codes of a first set-up, and is forgotten there and when the again
 * step's way back is used, so a set-up on a later visit, or new codes made afterwards, never lead to a
 * client's state that client no longer holds.
 */
final readonly class SetUpReturn
{
    /** How long it waits, in seconds: as long as a set-up waits. */
    public const int LIFE_SECONDS = WaitingSetUp::LIFE_SECONDS;

    /** Where it is kept in the browser's session. */
    private const string SESSION_KEY = 'secondFactorPages.setUpReturn';

    /**
     * Keep the address, in place of any kept before.
     *
     * @param  Session  $browser  The browser's session on the sign-in pages.
     * @param  SignInSession  $session  The sign-in session the browser was just signed in to.
     * @param  string  $address  An address on the sign-in pages, with its query.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function keep(Session $browser, SignInSession $session, string $address, CarbonImmutable $now): void
    {
        $browser->put(self::SESSION_KEY, ['session' => $session->public_id, 'address' => $address, 'until' => $now->addSeconds(self::LIFE_SECONDS)->getTimestamp()]);
    }

    /**
     * Start its time again, as a set-up begins or is confirmed. One that has run out, or is kept for
     * another sign-in session, is left as it is.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function keepOn(Session $browser, SignInSession $session, CarbonImmutable $now): void
    {
        $kept = $browser->get(self::SESSION_KEY);
        if (is_array($kept) && self::waiting($kept, $session, $now) !== null) {
            $browser->put(self::SESSION_KEY, ['until' => $now->addSeconds(self::LIFE_SECONDS)->getTimestamp()] + $kept);
        }
    }

    /**
     * Take it out, to lead the browser on: the address, while it waits for this sign-in session; null
     * otherwise. It is forgotten either way.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function take(Session $browser, SignInSession $session, CarbonImmutable $now): ?string
    {
        $kept = $browser->pull(self::SESSION_KEY);

        return is_array($kept) ? self::waiting($kept, $session, $now) : null;
    }

    /**
     * Forget it.
     *
     * @param  Session  $browser  The browser's session.
     */
    public static function forget(Session $browser): void
    {
        $browser->forget(self::SESSION_KEY);
    }

    /**
     * The address kept, while it is for this sign-in session and in its time; null otherwise.
     *
     * @param  array<array-key, mixed>  $kept  What is kept.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  CarbonImmutable  $now  The time now.
     */
    private static function waiting(array $kept, SignInSession $session, CarbonImmutable $now): ?string
    {
        return ($kept['session'] ?? null) === $session->public_id && is_string($kept['address'] ?? null)
            && is_int($kept['until'] ?? null) && $now->getTimestamp() < $kept['until']
            ? $kept['address']
            : null;
    }
}
