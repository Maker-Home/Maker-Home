<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Enums\SettingType;
use App\Support\Sessions\AgeLineSettings;
use App\Support\SettingDeclaration;
use App\Support\Settings\SettingChecks;
use App\Support\System\SystemSettings;

/**
 * The settings the people part reads (AGE-2, OPS-9).
 *
 * `ageBands` is declared here: the age each band starts at, youngest first, starting at 0, with the
 * default bands under 16, 16 to 17, and 18 and over. Its check and its reader are one function,
 * {@see self::ageBands()}, so a value the check lets through is always one the reader can read.
 * `idCheckSeconds` is how long an ID check seen for a change of another person's sign-in address allows
 * that change to be confirmed (MEM-21), at least ten minutes, by default two days, which outlasts
 * the confirming link. `ageBandNoticeDays` is how many days ahead of a birthday that moves a person into
 * another band the person and their guardians are told of it (AGE-7), at least one, by default thirty.
 * `affiliationExpiringNoticeDays` is how many days ahead of the day an affiliation for a lower price expires its
 * person is told of it (MEM-23), at least one, by default thirty, since an affiliation is renewed at a school.
 * The organization's time zone is the system part's setting and only read here.
 */
final class PeopleSettings
{
    /** The age bands. */
    public const string AGE_BANDS = 'ageBands';

    /** How long an ID check allows its change to be confirmed, in seconds. */
    public const string ID_CHECK_SECONDS = 'idCheckSeconds';

    /** How many days ahead a birthday that moves a person into another age band is told. */
    public const string AGE_BAND_NOTICE_DAYS = 'ageBandNoticeDays';

    /** How many days ahead an affiliation for a lower price that expires is told. */
    public const string AFFILIATION_EXPIRING_NOTICE_DAYS = 'affiliationExpiringNoticeDays';

    /** The organization's time zone, an IANA name, declared by the system part. */
    public const string TIME_ZONE = SystemSettings::ORGANIZATION_TIME_ZONE;

    /**
     * The settings this part declares.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::AGE_BANDS, SettingType::Structured, [0, 16, 18], itemType: SettingType::Integer),
            new SettingDeclaration(self::ID_CHECK_SECONDS, SettingType::Integer, 172_800),
            new SettingDeclaration(self::AGE_BAND_NOTICE_DAYS, SettingType::Integer, 30),
            new SettingDeclaration(self::AFFILIATION_EXPIRING_NOTICE_DAYS, SettingType::Integer, 30),
        ];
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
            self::AGE_BANDS => static function (string|int|bool|array $starts): ?string {
                $bands = is_array($starts) ? self::ageBands($starts) : 'The age groups are a list of ages.';

                return is_string($bands) ? $bands : null;
            },
            self::ID_CHECK_SECONDS => SettingChecks::atLeast(600),
            self::AGE_BAND_NOTICE_DAYS => SettingChecks::atLeast(1),
            self::AFFILIATION_EXPIRING_NOTICE_DAYS => SettingChecks::atLeast(1),
        ];
    }

    /**
     * The bands a stored value of `ageBands` makes, or what is wrong with it: a list of whole numbers of
     * years, the first 0, each greater than the one before, {@see AgeLineSettings::MOST} at most.
     *
     * @param  array<array-key, mixed>  $starts  The value as stored.
     * @return list<AgeBand>|string The bands, youngest first, or the problem, for the person who set it.
     */
    public static function ageBands(array $starts): array|string
    {
        if (! array_is_list($starts) || $starts === []) {
            return 'The age groups are a list of the age each group starts at, youngest first.';
        }
        if ($starts[0] !== 0) {
            return 'The first age group starts at 0.';
        }
        if (count($starts) > AgeLineSettings::MOST) {
            return 'You can set at most '.AgeLineSettings::MOST.' age groups. Remove one before you add another.';
        }
        $bands = [];
        foreach ($starts as $index => $from) {
            $until = $starts[$index + 1] ?? null;
            if (! is_int($from) || ($until !== null && ! is_int($until))) {
                return 'An age group starts at a whole number of years.';
            }
            if ($until !== null && $until <= $from) {
                return 'Each age group starts at a greater age than the one before.';
            }
            $bands[] = new AgeBand($from, $until);
        }

        return $bands;
    }
}
