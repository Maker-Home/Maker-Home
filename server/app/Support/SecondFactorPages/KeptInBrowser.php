<?php

declare(strict_types=1);

namespace App\Support\SecondFactorPages;

use Illuminate\Contracts\Session\Session;

/**
 * Two things the second factor's pages keep in the browser's server-side session for one answer
 * (docs/design.md SEC-2): what the server keeps of a passkey ceremony a page began, until the browser's
 * answer comes back to it, and a person's new recovery codes, from the moment they are made to the one
 * page that shows them. Each is taken out as it is read, so it is read once.
 */
final readonly class KeptInBrowser
{
    /** Where a ceremony is kept, before the name of the step that began it. */
    private const string CEREMONY_KEY = 'secondFactorPages.ceremony.';

    /** Where new recovery codes wait to be shown. */
    private const string RECOVERY_CODES_KEY = 'secondFactorPages.recoveryCodes';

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
     * Keep new recovery codes for the one page that shows them.
     *
     * @param  Session  $browser  The browser's session.
     * @param  list<string>  $codes  The codes, as they are shown.
     */
    public static function keepRecoveryCodes(Session $browser, #[\SensitiveParameter] array $codes): void
    {
        $browser->put(self::RECOVERY_CODES_KEY, $codes);
    }

    /**
     * Take the new recovery codes out to show them; an empty list once they have been shown.
     *
     * @param  Session  $browser  The browser's session.
     * @return list<string>
     */
    public static function takeRecoveryCodes(Session $browser): array
    {
        $codes = $browser->pull(self::RECOVERY_CODES_KEY);

        return is_array($codes) ? array_values(array_filter($codes, is_string(...))) : [];
    }
}
