<?php

declare(strict_types=1);

namespace App\Support\Agreements;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;
use App\Support\Settings\SettingChecks;

/**
 * The settings the agreements part reads (docs/design.md MEM-6, MIG-24, AGR-10, the plan's decision 44).
 *
 * `agreementsHoldMembershipsFrom` is the day agreements took effect here: a membership whose cover began
 * on or after it is held at pending until each agreement required on that day is signed for the person
 * it covers, and one whose cover began before it is never held. Empty, its default, agreements hold no
 * membership, so nothing is held until an admin says from when. A new day is tomorrow or later, so a hold
 * only ever starts ahead and nobody whose cover has begun turns pending mid-term; the day stored may be
 * written again, and emptied.
 *
 * `agreementsExpiringNoticesEnabled` and `agreementsExpiringNoticeDays` say whether, and how many days
 * ahead, a person whose signature of an agreement runs out is told so, with a link to sign it again
 * (AGR-10).
 */
final class AgreementsSettings
{
    /** The day agreements took effect here, `Y-m-d`, or empty. */
    public const string HOLD_MEMBERSHIPS_FROM = 'agreementsHoldMembershipsFrom';

    /**
     * Whether people are told ahead that their signature of an agreement runs out. Turned on, each day
     * every person whose signature of an agreement runs out within the days {@see EXPIRING_NOTICE_DAYS}
     * gives starts being told so, once, by email or chat message, with a link to sign it again. Off, nobody
     * is told and nothing is sent, a notice already announced among it; turned on again, each person due
     * is told from then.
     */
    public const string EXPIRING_NOTICES_ENABLED = 'agreementsExpiringNoticesEnabled';

    /** How many days before a signature runs out the person is told. */
    public const string EXPIRING_NOTICE_DAYS = 'agreementsExpiringNoticeDays';

    /** The days ahead until the setting is changed, as a certification's notice that it ends soon. */
    public const int DEFAULT_EXPIRING_NOTICE_DAYS = 14;

    /** The fewest days ahead the setting takes. */
    public const int LEAST_EXPIRING_NOTICE_DAYS = 1;

    /** The most days ahead the setting takes: the longest window of the report of waivers running out. */
    public const int MOST_EXPIRING_NOTICE_DAYS = 90;

    /**
     * The settings this part declares.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::HOLD_MEMBERSHIPS_FROM, SettingType::Text, ''),
            new SettingDeclaration(self::EXPIRING_NOTICES_ENABLED, SettingType::Boolean, false),
            new SettingDeclaration(self::EXPIRING_NOTICE_DAYS, SettingType::Integer, self::DEFAULT_EXPIRING_NOTICE_DAYS),
        ];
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
            self::EXPIRING_NOTICE_DAYS => SettingChecks::between(self::LEAST_EXPIRING_NOTICE_DAYS, self::MOST_EXPIRING_NOTICE_DAYS),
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
