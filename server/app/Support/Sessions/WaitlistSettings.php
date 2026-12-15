<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Enums\Sessions\WaitlistMode;
use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The two settings of how a session's waiting list works (docs/design.md EVT-31): the way a session follows
 * where it states none, which starts at everyone told, and the minutes a seat that opened is for those
 * waiting alone where everyone is told, which start at 30, 0 for none.
 */
final readonly class WaitlistSettings
{
    /** The way a session that states none follows, one of {@see WaitlistMode}'s values. */
    public const string MODE = 'sessionWaitlistMode';

    /** The minutes a seat that opened is for those waiting alone, where everyone is told; 0 for none. */
    public const string WINDOW_MINUTES = 'sessionWaitlistWindowMinutes';

    /** The default minutes. */
    public const int DEFAULT_WINDOW_MINUTES = 30;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::MODE, SettingType::Text, WaitlistMode::Everyone->value),
            new SettingDeclaration(self::WINDOW_MINUTES, SettingType::Integer, self::DEFAULT_WINDOW_MINUTES),
        ];
    }

    /**
     * What is wrong with a value of the way; null for none.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value sent.
     */
    public static function modeProblem(string|int|bool|array $value): ?string
    {
        return is_string($value) && WaitlistMode::tryFrom($value) !== null ? null : 'This is everyone or inTurn.';
    }
}
