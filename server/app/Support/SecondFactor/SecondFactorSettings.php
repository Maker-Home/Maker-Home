<?php

declare(strict_types=1);

namespace App\Support\SecondFactor;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;
use App\Support\Settings\SettingChecks;

/**
 * The settings the second factor part reads (docs/design.md SEC-63, R98): how many wrong answers for a
 * person cost nothing before each wrong answer makes the next one wait.
 */
final class SecondFactorSettings
{
    /** How many wrong second-factor answers in a day are checked with no wait. */
    public const string WRONG_ANSWERS_BEFORE_WAITING = 'wrongSecondFactorAnswersBeforeWaiting';

    /** The setting's default. */
    private const int WRONG_ANSWERS_BEFORE_WAITING_DEFAULT = 5;

    /** Its least value. */
    private const int WRONG_ANSWERS_BEFORE_WAITING_LEAST = 1;

    /**
     * The settings the part declares.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [new SettingDeclaration(self::WRONG_ANSWERS_BEFORE_WAITING, SettingType::Integer, self::WRONG_ANSWERS_BEFORE_WAITING_DEFAULT)];
    }

    /**
     * What each setting must be beyond its type, by name.
     *
     * @return array<string, \Closure(string|int|bool|array<array-key, mixed>): ?string>
     */
    public static function checks(): array
    {
        return [self::WRONG_ANSWERS_BEFORE_WAITING => SettingChecks::atLeast(self::WRONG_ANSWERS_BEFORE_WAITING_LEAST)];
    }
}
