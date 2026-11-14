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
 * it covers, and one whose cover began before it is never held. Empty, its default, agreements hold no
 * membership, so nothing is held until an admin says from when. A new day is tomorrow or later, so a hold
 * only ever starts ahead and nobody whose cover has begun turns pending mid-term; the day stored may be
 * written again, and emptied.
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
     * @param  \Closure(): string  $today  Today, `Y-m-d`, in the organization's days, read when a value is checked.
     * @param  \Closure(): string  $stored  The day stored now, or empty, read when a value is checked.
     * @return array<string, \Closure(string|int|bool|array<array-key, mixed>): ?string>
     */
    public static function checks(\Closure $today, \Closure $stored): array
    {
        return [
            self::HOLD_MEMBERSHIPS_FROM => static function (string|int|bool|array $day) use ($today, $stored): ?string {
                if (! is_string($day) || ($day !== '' && ! self::isDay($day))) {
                    return 'A day written Y-m-d, or empty for no day.';
                }
                if ($day === '' || $day > $today() || $day === $stored()) {
                    return null;
                }

                return 'A day after today: a hold starts ahead, so nobody whose cover has begun is held.';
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
