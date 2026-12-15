<?php

declare(strict_types=1);

namespace App\Support\SessionRequests;

use App\Enums\SessionRequests\SessionRequestsFrom;
use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The session requests part's setting (docs/design.md EVT-17, question 25): who may ask for a class, every
 * person signed in or only members, starting at everyone.
 */
final readonly class SessionRequestSettings
{
    /** Who may ask for a class: a value of {@see SessionRequestsFrom}. */
    public const string CLASS_REQUESTS_FROM = 'sessionRequestsFrom';

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [new SettingDeclaration(self::CLASS_REQUESTS_FROM, SettingType::Text, SessionRequestsFrom::Everyone->value)];
    }

    /**
     * The check of the setting: one of the values of {@see SessionRequestsFrom}.
     *
     * @return \Closure(string|int|bool|array<array-key, mixed>): ?string
     */
    public static function check(): \Closure
    {
        $values = array_map(static fn (SessionRequestsFrom $from): string => $from->value, SessionRequestsFrom::cases());

        return static fn (string|int|bool|array $value): ?string => is_string($value) && in_array($value, $values, true) ? null : 'This setting is one of: '.implode(', ', $values).'.';
    }
}
