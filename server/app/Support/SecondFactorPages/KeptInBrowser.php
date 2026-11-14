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
 * page that shows them. Each is taken out as it is read, so it is read once. New recovery codes are kept
 * for the sign-in session they were made in and for a few minutes, and are shown to that sign-in session
 * alone: a person who signs in next on the same browser is never shown them.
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
     * @param  string  $step  The step that began it, such as `signIn`, `proof`, `change` or `register`.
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
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function keepRecoveryCodes(Session $browser, SignInSession $session, #[\SensitiveParameter] array $codes, CarbonImmutable $now): void
    {
        $browser->put(self::RECOVERY_CODES_KEY, ['session' => $session->public_id, 'until' => $now->addSeconds(self::RECOVERY_CODES_SECONDS)->getTimestamp(), 'codes' => $codes]);
    }

    /**
     * Whether new recovery codes wait to be shown to this sign-in session, within their time. They stay
     * kept: a set-up's confirm pressed twice sends the second press on to the page that shows them.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function recoveryCodesWait(Session $browser, SignInSession $session, CarbonImmutable $now): bool
    {
        $kept = $browser->get(self::RECOVERY_CODES_KEY);

        return is_array($kept) && ($kept['session'] ?? null) === $session->public_id && is_int($kept['until'] ?? null) && $now->getTimestamp() < $kept['until'] && is_array($kept['codes'] ?? null);
    }

    /**
     * Take the new recovery codes out to show them; an empty list once they have been shown, and for
     * another sign-in session or past their time, the codes being forgotten either way.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInSession  $session  The browser's sign-in session.
     * @param  CarbonImmutable  $now  The time now.
     * @return list<string>
     */
    public static function takeRecoveryCodes(Session $browser, SignInSession $session, CarbonImmutable $now): array
    {
        $kept = $browser->pull(self::RECOVERY_CODES_KEY);
        if (! is_array($kept) || ($kept['session'] ?? null) !== $session->public_id || ! is_int($kept['until'] ?? null) || $now->getTimestamp() >= $kept['until'] || ! is_array($kept['codes'] ?? null)) {
            return [];
        }

        return array_values(array_filter($kept['codes'], is_string(...)));
    }
}
