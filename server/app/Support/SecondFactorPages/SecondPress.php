<?php

declare(strict_types=1);

namespace App\Support\SecondFactorPages;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;

/**
 * A right answer to a step pressed twice (docs/design.md R96, R128): an answer that arrives twice within
 * ten seconds is one answer. One browser's requests are answered one at a time, so the second press
 * reads what the first left in the browser's session: where the first sent the browser, for what it was
 * given. The second is sent there too, and nothing is checked, counted or given a second time. From any
 * other browser, or later, nothing changes.
 */
final readonly class SecondPress
{
    /** How long a press counts as the same answer, in seconds. */
    public const int SECONDS = 10;

    /** Where a note is kept, before the step's name. */
    private const string SESSION_KEY = 'secondFactorPages.pressed.';

    /**
     * Note where a step's right answer sent the browser, in place of any note of that step before.
     *
     * @param  Session  $browser  The browser's session on the sign-in pages.
     * @param  string  $step  The step's name.
     * @param  string  $for  What the answer was given for: the sign-in session started, or the proof given.
     * @param  string  $address  Where the browser was sent.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function note(Session $browser, string $step, string $for, string $address, CarbonImmutable $now): void
    {
        $browser->put(self::SESSION_KEY.$step, ['for' => $for, 'address' => $address, 'until' => $now->addSeconds(self::SECONDS)->getTimestamp()]);
    }

    /**
     * Where the first press of a step sent the browser, for the same thing within the time; null otherwise.
     *
     * @param  Session  $browser  The browser's session.
     * @param  string  $step  The step's name.
     * @param  string  $for  What this press is for.
     * @param  CarbonImmutable  $now  The time now.
     */
    public static function recall(Session $browser, string $step, string $for, CarbonImmutable $now): ?string
    {
        $kept = $browser->get(self::SESSION_KEY.$step);

        return is_array($kept) && ($kept['for'] ?? null) === $for && is_string($kept['address'] ?? null)
            && is_int($kept['until'] ?? null) && $now->getTimestamp() < $kept['until']
            ? $kept['address']
            : null;
    }
}
