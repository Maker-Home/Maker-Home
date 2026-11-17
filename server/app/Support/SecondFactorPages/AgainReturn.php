<?php

declare(strict_types=1);

namespace App\Support\SecondFactorPages;

use App\Models\SignIn\SignInSession;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;

/**
 * The way back to a client while a person gives their second factor again (docs/design.md SEC-21, R127):
 * the client's registered return address and its state, kept in the browser's session for the sign-in
 * session the browser held when the client sent it, so the step's forms and a second factor set up
 * meanwhile can send the browser back. It is taken out when it is used.
 *
 * It is kept for as long as the step it serves is open: a few minutes from the client's sending, and the
 * time starts again when a set-up begins and when one is confirmed, so a person who must first install
 * an app, or who proves by an emailed link, still goes back from the recovery codes' Done. One that ran
 * out ends there at the factors page, which says to go back to where the person came from.
 */
final readonly class AgainReturn
{
    /** How long the way back waits from the step it serves opening, in seconds: as long as a set-up waits. */
    public const int LIFE_SECONDS = WaitingSetUp::LIFE_SECONDS;

    /** What the factors page says once a way back ran out before the set-up was done. */
    public const string LAPSED = 'Your second factor is set up. The link back to where you came from expired meanwhile: go back there to carry on.';

    /** Where it is kept in the browser's session. */
    private const string SESSION_KEY = 'secondFactorPages.again';

    /**
     * Keep the way back, in place of any kept before.
     *
     * @param  Session  $browser  The browser's session on the sign-in pages.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  string  $address  The client's return address, one it registered.
     * @param  string  $state  The client's state.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function keep(Session $browser, SignInSession $session, string $address, string $state, CarbonImmutable $now): void
    {
        $browser->put(self::SESSION_KEY, ['session' => $session->public_id, 'address' => $address, 'state' => $state, 'until' => $now->addSeconds(self::LIFE_SECONDS)->getTimestamp()]);
    }

    /**
     * The address to send the browser back to, with the state, while the way back waits for this sign-in
     * session; null otherwise. It stays kept.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function waiting(Session $browser, SignInSession $session, CarbonImmutable $now): ?string
    {
        $kept = $browser->get(self::SESSION_KEY);

        return is_array($kept) && ($kept['session'] ?? null) === $session->public_id && is_string($kept['address'] ?? null)
            && is_string($kept['state'] ?? null) && is_int($kept['until'] ?? null) && $now->getTimestamp() < $kept['until']
            ? self::to($kept['address'], ['state' => $kept['state']])
            : null;
    }

    /**
     * Take the way back out, to use it: the address with the state; null as {@see waiting()} answers.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function take(Session $browser, SignInSession $session, CarbonImmutable $now): ?string
    {
        $address = self::waiting($browser, $session, $now);
        $browser->forget(self::SESSION_KEY);

        return $address;
    }

    /**
     * Start the way back's time again, as a step it serves opens: a set-up begun or confirmed. One that has
     * run out, or is kept for another sign-in session, is left as it is.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function keepOn(Session $browser, SignInSession $session, CarbonImmutable $now): void
    {
        $kept = $browser->get(self::SESSION_KEY);
        if (is_array($kept) && self::waiting($browser, $session, $now) !== null) {
            $browser->put(self::SESSION_KEY, ['until' => $now->addSeconds(self::LIFE_SECONDS)->getTimestamp()] + $kept);
        }
    }

    /**
     * Whether a way back was kept for this sign-in session and has run out. It stays kept.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function ranOut(Session $browser, SignInSession $session, CarbonImmutable $now): bool
    {
        $kept = $browser->get(self::SESSION_KEY);

        return is_array($kept) && ($kept['session'] ?? null) === $session->public_id && is_int($kept['until'] ?? null) && $now->getTimestamp() >= $kept['until'];
    }

    /**
     * A client's address with what it is told added to its query.
     *
     * @param  string  $address  The client's return address.
     * @param  array<string, string>  $told  The state, and the error where there is one.
     */
    public static function to(string $address, array $told): string
    {
        return $address.(str_contains($address, '?') ? '&' : '?').http_build_query($told);
    }
}
