<?php

declare(strict_types=1);

namespace App\Support\SecondFactorPages;

use App\Enums\SignIn\SignInFactor;
use App\Models\SignInPages\SignInLink;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;

/**
 * A second factor just given on the sign-in pages for one set-up or reset link (docs/design.md SEC-2,
 * SEC-20): it is kept in the browser's session, for that link, for a few minutes, so the page the link
 * opened may then set the person's password and finish their sign-in with both factors. Setting the
 * password uses it up.
 */
final readonly class LinkReauthentication
{
    /** How long a reauthentication waits for its link, in seconds. */
    public const int LIFE_SECONDS = 600;

    /** Where it is kept in the browser's session. */
    private const string SESSION_KEY = 'secondFactorPages.linkReauthentication';

    /**
     * Keep a reauthentication for a link, in place of any kept before.
     *
     * @param  Session  $browser  The browser's session on the sign-in pages.
     * @param  SignInLink  $link  The link it was given for.
     * @param  SignInFactor  $factor  The second factor given.
     * @param  CarbonImmutable  $now  The time it was given.
     */
    public static function keep(Session $browser, SignInLink $link, SignInFactor $factor, CarbonImmutable $now): void
    {
        $browser->put(self::SESSION_KEY, ['link' => $link->public_id, 'factor' => $factor->value, 'until' => $now->addSeconds(self::LIFE_SECONDS)->getTimestamp()]);
    }

    /**
     * The factor kept for a link while it is in its time, left in place; null otherwise.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInLink  $link  The link the browser opened.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function kept(Session $browser, SignInLink $link, CarbonImmutable $now): ?SignInFactor
    {
        $kept = $browser->get(self::SESSION_KEY);

        return self::read(is_array($kept) ? $kept : null, $link, $now);
    }

    /**
     * The factor kept for a link while it is in its time, taken out of the browser's session; null
     * otherwise.
     *
     * @param  Session  $browser  The browser's session.
     * @param  SignInLink  $link  The link the browser opened.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function take(Session $browser, SignInLink $link, CarbonImmutable $now): ?SignInFactor
    {
        $kept = $browser->pull(self::SESSION_KEY);

        return self::read(is_array($kept) ? $kept : null, $link, $now);
    }

    /**
     * What was kept, when it is for the link, a second factor, and in its time.
     *
     * @param  ?array<array-key, mixed>  $kept  What the browser's session held; null when it held nothing
     *                                          that could be one.
     * @param  SignInLink  $link  The link.
     * @param  CarbonImmutable  $now  The time now.
     */
    private static function read(?array $kept, SignInLink $link, CarbonImmutable $now): ?SignInFactor
    {
        if ($kept === null || ($kept['link'] ?? null) !== $link->public_id || ! is_int($kept['until'] ?? null) || $now->getTimestamp() >= $kept['until'] || ! is_string($kept['factor'] ?? null)) {
            return null;
        }
        $factor = SignInFactor::tryFrom($kept['factor']);

        return $factor !== null && $factor->isSecondFactor() ? $factor : null;
    }
}
