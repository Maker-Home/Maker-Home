<?php

declare(strict_types=1);

namespace App\Support\SecondFactorPages;

use App\Models\SignIn\SignInSession;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;

/**
 * A removal pressed twice (docs/design.md SEC-2, R128): the factor a removal took away, noted in the
 * browser's session for its sign-in session and for the seconds a press counts as the same one
 * ({@see SecondPress::SECONDS}), with what the page said. A second press for that factor in that time
 * finds no factor and is answered as the first was; any other id, another person's among them, is still
 * not found.
 */
final readonly class RemovedFactor
{
    /** Where it is kept in the browser's session. */
    private const string SESSION_KEY = 'secondFactorPages.removed';

    /**
     * Note a factor just removed, in place of any noted before.
     *
     * @param  Session  $browser  The browser's session on the sign-in pages.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  string  $factorId  The removed factor's id, as the address carried it.
     * @param  string  $status  What the page said once it was removed.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function note(Session $browser, SignInSession $session, string $factorId, string $status, CarbonImmutable $now): void
    {
        $browser->put(self::SESSION_KEY, ['session' => $session->public_id, 'factor' => $factorId, 'status' => $status, 'until' => $now->addSeconds(SecondPress::SECONDS)->getTimestamp()]);
    }

    /**
     * What the page said for the removal of this factor in this sign-in session, within the seconds; null
     * otherwise.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  string  $factorId  The factor's id, as the address carried it.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function recall(Session $browser, SignInSession $session, string $factorId, CarbonImmutable $now): ?string
    {
        $kept = $browser->get(self::SESSION_KEY);

        return is_array($kept) && ($kept['session'] ?? null) === $session->public_id && is_string($kept['factor'] ?? null)
            && hash_equals($kept['factor'], $factorId) && is_string($kept['status'] ?? null)
            && is_int($kept['until'] ?? null) && $now->getTimestamp() < $kept['until']
            ? $kept['status']
            : null;
    }
}
