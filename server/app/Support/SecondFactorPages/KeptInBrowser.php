<?php

declare(strict_types=1);

namespace App\Support\SecondFactorPages;

use App\Models\SignIn\SignInSession;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;

/**
 * Two things the second factor's pages keep in the browser's server-side session for one answer
 * (docs/design.md SEC-2): what the server keeps of a passkey ceremony a page began, until the browser's
 * answer comes back to it, and a person's new recovery codes, from the moment they are made to the one
 * page that shows them. A ceremony is taken out as it is read, so it is read once. New recovery codes are
 * kept for the sign-in session they were made in and for a few minutes, and are shown to that sign-in
 * session alone: a person who signs in next on the same browser is never shown them. Once shown they stay
 * for the seconds a press counts as the same one, and are drawn again in that time only for a set-up's
 * confirm pressed again (R128); a reload of the page shows nothing.
 */
final readonly class KeptInBrowser
{
    /** Where a ceremony is kept, before the name of the step that began it. */
    private const string CEREMONY_KEY = 'secondFactorPages.ceremony.';

    /** Where new recovery codes wait to be shown. */
    private const string RECOVERY_CODES_KEY = 'secondFactorPages.recoveryCodes';

    /** How long new recovery codes wait to be shown, in seconds. */
    public const int RECOVERY_CODES_SECONDS = 600;

    /**
     * Keep what the server keeps of a ceremony, in place of one the same step began before.
     *
     * @param  Session  $browser  The browser's session on the sign-in pages.
     * @param  string  $step  The step that began it, such as `signIn`, `reauthentication`, `change` or `register`.
     * @param  string  $kept  The ceremony's options as the server keeps them.
     */
    public static function keepCeremony(Session $browser, string $step, string $kept): void
    {
        $browser->put(self::CEREMONY_KEY.$step, $kept);
    }

    /**
     * Take back a ceremony a step began; null when it began none.
     *
     * @param  Session  $browser  The browser's session.
     * @param  string  $step  The step.
     */
    public static function takeCeremony(Session $browser, string $step): ?string
    {
        $kept = $browser->pull(self::CEREMONY_KEY.$step);

        return is_string($kept) ? $kept : null;
    }

    /**
     * Keep new recovery codes for the one page that shows them, to the sign-in session they were made in.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  list<string>  $codes  The codes, as they are shown.
     * @param  bool  $firstSetUp  Whether they come with the person's first second factor, set up just now.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function keepRecoveryCodes(Session $browser, SignInSession $session, #[\SensitiveParameter] array $codes, bool $firstSetUp, CarbonImmutable $now): void
    {
        $browser->put(self::RECOVERY_CODES_KEY, ['session' => $session->public_id, 'until' => $now->addSeconds(self::RECOVERY_CODES_SECONDS)->getTimestamp(), 'codes' => $codes, 'first' => $firstSetUp]);
    }

    /**
     * Whether a press of a set-up's confirm finds new recovery codes for this sign-in session: waiting to
     * be shown within their time, or shown within the seconds a press counts as the same one
     * ({@see SecondPress::SECONDS}). Codes shown are then drawn once more, so a second press that lands
     * after the browser fetched the page for the first, whose answer the browser dropped, still shows them
     * with the same Done.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function recoveryCodesPressedAgain(Session $browser, SignInSession $session, CarbonImmutable $now): bool
    {
        $kept = self::recoveryCodesKept($browser, $session, $now);
        if ($kept === null) {
            return false;
        }
        if (is_string($kept['done'] ?? null)) {
            $browser->put(self::RECOVERY_CODES_KEY, ['again' => true] + $kept);
        }

        return true;
    }

    /**
     * The new recovery codes to show to this sign-in session; null when none are kept for it in their
     * time, once they have been shown, and for another sign-in session, the codes being forgotten then.
     * Codes not yet shown come with no Done, which the page works out and gives {@see shownRecoveryCodes()};
     * codes shown moments ago and pressed for again come with the Done they were shown with, this once.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  CarbonImmutable  $now  The time now.
     * @return ?array{codes: list<string>, firstSetUp: bool, done: ?string, status: ?string}
     */
    public static function recoveryCodesToShow(Session $browser, SignInSession $session, CarbonImmutable $now): ?array
    {
        $kept = self::recoveryCodesKept($browser, $session, $now);
        if ($kept === null || (is_string($kept['done'] ?? null) && ($kept['again'] ?? false) !== true)) {
            return null;
        }
        if (is_string($kept['done'] ?? null)) {
            $browser->put(self::RECOVERY_CODES_KEY, ['again' => false] + $kept);
        }

        return [
            'codes' => array_values(array_filter((array) $kept['codes'], is_string(...))),
            'firstSetUp' => ($kept['first'] ?? false) === true,
            'done' => is_string($kept['done'] ?? null) ? $kept['done'] : null,
            'status' => is_string($kept['status'] ?? null) ? $kept['status'] : null,
        ];
    }

    /**
     * Note that the codes were shown, with the Done and the words they were shown with, for the seconds a
     * press counts as the same one; they are then forgotten.
     *
     * @param  Session  $browser  The browser's session.
     * @param  string  $done  Where Done led.
     * @param  ?string  $status  What the page said beside them; null for nothing.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function shownRecoveryCodes(Session $browser, string $done, ?string $status, CarbonImmutable $now): void
    {
        $kept = $browser->get(self::RECOVERY_CODES_KEY);
        if (is_array($kept)) {
            $browser->put(self::RECOVERY_CODES_KEY, ['done' => $done, 'status' => $status, 'again' => false, 'until' => $now->addSeconds(SecondPress::SECONDS)->getTimestamp()] + $kept);
        }
    }

    /**
     * The recovery codes kept for this sign-in session in their time; null otherwise, anything else kept
     * being forgotten.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  CarbonImmutable  $now  The time now.
     * @return ?array<array-key, mixed>
     */
    private static function recoveryCodesKept(Session $browser, SignInSession $session, CarbonImmutable $now): ?array
    {
        $kept = $browser->get(self::RECOVERY_CODES_KEY);
        if (! is_array($kept) || ($kept['session'] ?? null) !== $session->public_id || ! is_int($kept['until'] ?? null) || $now->getTimestamp() >= $kept['until'] || ! is_array($kept['codes'] ?? null)) {
            $browser->forget(self::RECOVERY_CODES_KEY);

            return null;
        }

        return $kept;
    }
}
