<?php

declare(strict_types=1);

namespace App\Support\Agreements;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The setting the agreements part reads (docs/design.md MEM-6, MIG-24, the plan's decision 44).
 *
 * `agreementsHoldMembershipsFrom` is the day agreements took effect here: a membership whose cover began
 * on or after it is held at pending until each agreement required on that day is signed for the person
 * it covers, and one whose cover began before it, as every membership brought from the old system did,
 * is never held. Empty, its default, agreements hold no membership, so nothing is held until an admin
 * says from when.
 */
final class AgreementsSettings
{
    /** The day agreements took effect here, `Y-m-d`, or empty. */
    public const string HOLD_MEMBERSHIPS_FROM = 'agreementsHoldMembershipsFrom';

    /**
     * The settings this part declares.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [new SettingDeclaration(self::HOLD_MEMBERSHIPS_FROM, SettingType::Text, '')];
    }

    /**
     * What each setting this part declares must be beyond its type, by name: given a value, what is
     * wrong with it, or null.
     *
     * @return array<string, \Closure(string|int|bool|array<array-key, mixed>): ?string>
     */
    public static function checks(): array
    {
        return [
            self::HOLD_MEMBERSHIPS_FROM => static function (string|int|bool|array $day): ?string {
                return is_string($day) && ($day === '' || self::isDay($day)) ? null : 'A day written Y-m-d, or empty for no day.';
            },
        ];
    }

    /**
     * Whether a text is a day that exists, written `Y-m-d`.
     *
     * @param  string  $text  The text.
     */
    public static function isDay(string $text): bool
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $text, new \DateTimeZone('UTC'));

        return $day !== false && $day->format('Y-m-d') === $text;
    }
}
