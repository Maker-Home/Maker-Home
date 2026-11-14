<?php

declare(strict_types=1);

namespace App\Support\CheckoutGuard;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of the checkout guard (docs/design.md SEC-12, SEC-15): the window declines are counted
 * over, the two numbers, and the challenge plugin checkouts are asked through.
 */
final readonly class CheckoutGuardSettings
{
    /** The minutes declines are counted over, back from now. */
    public const string WINDOW_MINUTES = 'checkoutGuardWindowMinutes';

    /**
     * The first number: once one source has this many declines in the window, every checkout asks a
     * challenge first.
     */
    public const string CHALLENGE_DECLINES = 'checkoutChallengeDeclines';

    /**
     * The second number: once one source has this many declines in the window since checkout was last
     * resumed, public checkout pauses by itself until an admin resumes it. A number at or below the first
     * counts as the first plus one, so a challenge is always asked before the pause.
     */
    public const string PAUSE_DECLINES = 'checkoutPauseDeclines';

    /**
     * The id of the challenge plugin checkouts are asked through. Empty means the one challenge plugin in
     * use, when there is exactly one.
     */
    public const string CHALLENGE_PLUGIN = 'checkoutChallengePlugin';

    /** The default window: an hour. */
    public const int DEFAULT_WINDOW_MINUTES = 60;

    /** The default first number. */
    public const int DEFAULT_CHALLENGE_DECLINES = 5;

    /** The default second number. */
    public const int DEFAULT_PAUSE_DECLINES = 20;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::WINDOW_MINUTES, SettingType::Integer, self::DEFAULT_WINDOW_MINUTES),
            new SettingDeclaration(self::CHALLENGE_DECLINES, SettingType::Integer, self::DEFAULT_CHALLENGE_DECLINES),
            new SettingDeclaration(self::PAUSE_DECLINES, SettingType::Integer, self::DEFAULT_PAUSE_DECLINES),
            new SettingDeclaration(self::CHALLENGE_PLUGIN, SettingType::Text, ''),
        ];
    }
}
