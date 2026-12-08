<?php

declare(strict_types=1);

namespace App\Support\Violations;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The two thresholds of points (docs/design.md VIO-1, VIO-4, OPS-9): the points at which the board is asked to
 * suspend a person, and those at which it is asked to end their membership. The second is never below the first.
 */
final readonly class ViolationSettings
{
    /** The points at which a person is at the suspension threshold. */
    public const string SUSPEND_AT_POINTS = 'violationSuspendAtPoints';

    /** The points at which a person is at the ending threshold. */
    public const string END_AT_POINTS = 'violationEndAtPoints';

    /** The suspension threshold an install starts with. */
    public const int DEFAULT_SUSPEND_AT_POINTS = 2;

    /** The ending threshold an install starts with. */
    public const int DEFAULT_END_AT_POINTS = 3;

    /** The fewest points a threshold is set at. */
    public const int FEWEST_POINTS = 1;

    /** The most points a threshold is set at. */
    public const int MOST_POINTS = 100;

    /** The lock both thresholds are set under, so each is checked against the other as stored. */
    public const string THRESHOLDS_LOCK = 'settings.violationThresholds';

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::SUSPEND_AT_POINTS, SettingType::Integer, self::DEFAULT_SUSPEND_AT_POINTS),
            new SettingDeclaration(self::END_AT_POINTS, SettingType::Integer, self::DEFAULT_END_AT_POINTS),
        ];
    }

    /**
     * What is wrong with a value of the suspension threshold; null when nothing is: a whole number from 1 to
     * 100, and not above the ending threshold.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value.
     * @param  \Closure(): int  $endAt  The ending threshold as stored.
     */
    public static function suspendProblem(string|int|bool|array $value, \Closure $endAt): ?string
    {
        if (! is_int($value) || $value < self::FEWEST_POINTS || $value > self::MOST_POINTS) {
            return 'Enter a whole number of points from 1 to 100.';
        }

        return $value > $endAt() ? 'The suspension threshold can\'t be above the ending threshold.' : null;
    }

    /**
     * What is wrong with a value of the ending threshold; null when nothing is: a whole number from 1 to 100,
     * and not below the suspension threshold.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value.
     * @param  \Closure(): int  $suspendAt  The suspension threshold as stored.
     */
    public static function endProblem(string|int|bool|array $value, \Closure $suspendAt): ?string
    {
        if (! is_int($value) || $value < self::FEWEST_POINTS || $value > self::MOST_POINTS) {
            return 'Enter a whole number of points from 1 to 100.';
        }

        return $value < $suspendAt() ? 'The ending threshold can\'t be below the suspension threshold.' : null;
    }
}
