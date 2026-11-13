<?php

declare(strict_types=1);

namespace App\Support\SecondFactorPages;

use App\Models\SignIn\SignInSession;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;

/**
 * A second factor just given on the sign-in pages for one change on the security page (docs/design.md
 * SEC-59: each time): it is kept in the browser's session, for the sign-in session it was given in,
 * for a few minutes, and the change it lets through uses it up. Beside it is kept the page the person
 * goes back to, where the change is made.
 */
final readonly class ChangeProof
{
    /** How long a proof waits for its change, in seconds. */
    public const int LIFE_SECONDS = 300;

    /** Where it is kept in the browser's session. */
    private const string SESSION_KEY = 'secondFactorPages.changeProof';

    /** Where the page to go back to is kept. */
    private const string RETURN_KEY = 'secondFactorPages.changeReturn';

    /**
     * Keep a proof for one change in a sign-in session, in place of any kept before.
     *
     * @param  Session  $browser  The browser's session on the sign-in pages.
     * @param  SignInSession  $session  The sign-in session the factor was given in.
     * @param  CarbonImmutable  $now  The time it was given.
     */
    public static function keep(Session $browser, SignInSession $session, CarbonImmutable $now): void
    {
        $browser->put(self::SESSION_KEY, ['session' => $session->public_id, 'until' => $now->addSeconds(self::LIFE_SECONDS)->getTimestamp()]);
    }

    /**
     * Use up the proof kept for a sign-in session: whether one was kept and is still in its time.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The sign-in session the change is made in.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function take(Session $browser, SignInSession $session, CarbonImmutable $now): bool
    {
        $kept = $browser->pull(self::SESSION_KEY);

        return is_array($kept) && ($kept['session'] ?? null) === $session->public_id
            && is_int($kept['until'] ?? null) && $now->getTimestamp() < $kept['until'];
    }

    /**
     * Note the page to go back to once the factor is given.
     *
     * @param  Session  $browser  The browser's session.
     * @param  string  $address  A path on the security pages.
     */
    public static function returnTo(Session $browser, string $address): void
    {
        $browser->put(self::RETURN_KEY, $address);
    }

    /**
     * The page to go back to, taken out of the browser's session; the security page when none was noted.
     *
     * @param  Session  $browser  The browser's session.
     * @param  string  $otherwise  Where to go when none was noted.
     */
    public static function returnAddress(Session $browser, string $otherwise): string
    {
        $address = $browser->pull(self::RETURN_KEY);

        return is_string($address) && str_starts_with($address, '/signIn/security') ? $address : $otherwise;
    }
}
