<?php

declare(strict_types=1);

namespace App\Support\CheckoutGuard;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of the checkout guard (docs/design.md SEC-12, SEC-15): the window it counts over, the two
 * numbers for one source, the two numbers for every public form together, and the challenge plugin
 * checkouts are asked through.
 *
 * Each number is applied above the one before it, whatever is stored: the challenge's above one source's
 * declines, and the pause's above the challenge's, so one source never acts on anybody but itself and a
 * challenge is always asked before the pause.
 */
final readonly class CheckoutGuardSettings
{
    /** The minutes counted over, back from now. */
    public const string WINDOW_MINUTES = 'checkoutGuardWindowMinutes';

    /**
     * The declines of one source in the window at which that source's own checkouts are refused until the
     * window passes: one address, one email address typed, one link or one signed-in payer.
     */
    public const string SOURCE_DECLINES = 'checkoutSourceDeclines';

    /**
     * The checkouts one source may start in the window, so what is in flight from it is bounded before any
     * outcome is known; past it its own checkouts are refused until the window passes.
     */
    public const string SOURCE_STARTS = 'checkoutSourceStarts';

    /**
     * The declines of every public form together in the window at which every public checkout asks a
     * challenge first. Applied as at least one more than one source's number.
     */
    public const string CHALLENGE_DECLINES = 'checkoutChallengeDeclines';

    /**
     * The declines of every public form together in the window since checkout was last resumed at which
     * public checkout pauses by itself until an admin resumes it. Applied as at least one more than the
     * challenge's number, so a challenge is always asked before the pause.
     */
    public const string PAUSE_DECLINES = 'checkoutPauseDeclines';

    /**
     * The id of the challenge plugin checkouts are asked through. Empty means the one challenge plugin in
     * use, when there is exactly one.
     */
    public const string CHALLENGE_PLUGIN = 'checkoutChallengePlugin';

    /** The default window: an hour. */
    public const int DEFAULT_WINDOW_MINUTES = 60;

    /** The default number of declines for one source. */
    public const int DEFAULT_SOURCE_DECLINES = 5;

    /** The default number of starts for one source. */
    public const int DEFAULT_SOURCE_STARTS = 30;

    /** The default challenge's number, for every public form together. */
    public const int DEFAULT_CHALLENGE_DECLINES = 10;

    /** The default pause's number, for every public form together. */
    public const int DEFAULT_PAUSE_DECLINES = 30;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::WINDOW_MINUTES, SettingType::Integer, self::DEFAULT_WINDOW_MINUTES),
            new SettingDeclaration(self::SOURCE_DECLINES, SettingType::Integer, self::DEFAULT_SOURCE_DECLINES),
            new SettingDeclaration(self::SOURCE_STARTS, SettingType::Integer, self::DEFAULT_SOURCE_STARTS),
            new SettingDeclaration(self::CHALLENGE_DECLINES, SettingType::Integer, self::DEFAULT_CHALLENGE_DECLINES),
            new SettingDeclaration(self::PAUSE_DECLINES, SettingType::Integer, self::DEFAULT_PAUSE_DECLINES),
            new SettingDeclaration(self::CHALLENGE_PLUGIN, SettingType::Text, ''),
        ];
    }
}
