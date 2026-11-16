<?php

declare(strict_types=1);

namespace App\Support\SignInPages;

use App\Enums\SignInPages\SecurityChange;
use App\Models\SignIn\SignInSession;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;

/**
 * The mark an emailed security reauthentication's link leaves in the browser that pressed it (docs/design.md
 * SEC-59, R91): that the person proved, by their mailbox, for one change on the security pages, in one
 * sign-in session, at one moment. It is kept in the browser's session, and the change it allows uses it
 * up; it allows nothing else and nothing after its time.
 */
final readonly class SecurityLinkMark
{
    /** Where it is kept in the browser's session. */
    private const string SESSION_KEY = 'signInPages.securityLinkMark';

    /**
     * Keep the mark, in place of any kept before.
     *
     * @param  Session  $browser  The browser's session on the sign-in pages.
     * @param  SignInSession  $session  The sign-in session that asked for the link.
     * @param  SecurityChange  $change  The change it allows.
     * @param  CarbonImmutable  $at  When the link was pressed.
     */
    public static function keep(Session $browser, SignInSession $session, SecurityChange $change, CarbonImmutable $at): void
    {
        $browser->put(self::SESSION_KEY, ['session' => $session->public_id, 'change' => $change->value, 'at' => $at->getTimestamp()]);
    }

    /**
     * Whether a mark waits for a change in a sign-in session, still within its time, without using it.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The sign-in session the change is made in.
     * @param  SecurityChange  $change  The change.
     * @param  CarbonImmutable  $since  The earliest moment a mark still counts from.
     */
    public static function waits(Session $browser, SignInSession $session, SecurityChange $change, CarbonImmutable $since): bool
    {
        $kept = $browser->get(self::SESSION_KEY);

        return is_array($kept) && ($kept['session'] ?? null) === $session->public_id && ($kept['change'] ?? null) === $change->value
            && is_int($kept['at'] ?? null) && $kept['at'] >= $since->getTimestamp();
    }

    /**
     * Use the mark up for a change: whether one waited for it.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The sign-in session the change is made in.
     * @param  SecurityChange  $change  The change.
     * @param  CarbonImmutable  $since  The earliest moment a mark still counts from.
     */
    public static function take(Session $browser, SignInSession $session, SecurityChange $change, CarbonImmutable $since): bool
    {
        if (! self::waits($browser, $session, $change, $since)) {
            return false;
        }
        $browser->forget(self::SESSION_KEY);

        return true;
    }
}
