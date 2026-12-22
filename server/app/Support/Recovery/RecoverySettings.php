<?php

declare(strict_types=1);

namespace App\Support\Recovery;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of recovery (docs/design.md PAY-21, PAY-23, PAY-26, D63): the days after a case opens on
 * which a charge that may work later is tried again, the day the admins step in personally, how many
 * days before grace ends the final notice goes, and whether it also goes by text, which starts off. The steps of each sequence are the notifications part's
 * settings, one for each sequence, declared with it.
 */
final readonly class RecoverySettings
{
    /** The days after a case opened on which its charge is tried again, ascending: a list of whole numbers. */
    public const string RETRY_DAYS = 'recoveryRetryDays';

    /** The day after a case opened on which it goes to the admins for a personal contact. */
    public const string NEEDS_CONTACT_DAY = 'recoveryNeedsContactDay';

    /** How many days before a membership's grace ends its final notice goes. */
    public const string FINAL_NOTICE_DAYS_BEFORE = 'recoveryFinalNoticeDaysBefore';

    /** Whether the final notice before a membership's grace ends also goes by text, to a payer who agreed to texts. */
    public const string FINAL_NOTICE_BY_TEXT = 'recoveryFinalNoticeByText';

    /** The default days of the retries (D63). */
    public const array DEFAULT_RETRY_DAYS = [3, 7];

    /** The default day for a personal contact (D63). */
    public const int DEFAULT_NEEDS_CONTACT_DAY = 7;

    /** The default days before grace ends of the final notice. */
    public const int DEFAULT_FINAL_NOTICE_DAYS_BEFORE = 2;

    /** The most retries a case has. */
    public const int MOST_RETRIES = 5;

    /** The latest day a retry is made, after the case opened. */
    public const int LATEST_RETRY_DAY = 60;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::RETRY_DAYS, SettingType::Structured, self::DEFAULT_RETRY_DAYS, itemType: SettingType::Integer),
            new SettingDeclaration(self::NEEDS_CONTACT_DAY, SettingType::Integer, self::DEFAULT_NEEDS_CONTACT_DAY),
            new SettingDeclaration(self::FINAL_NOTICE_DAYS_BEFORE, SettingType::Integer, self::DEFAULT_FINAL_NOTICE_DAYS_BEFORE),
            new SettingDeclaration(self::FINAL_NOTICE_BY_TEXT, SettingType::Boolean, false),
        ];
    }

    /**
     * What is wrong with a value of the retry days; null when nothing is. The days are a list of no more
     * than {@see MOST_RETRIES} whole numbers from 1 to {@see LATEST_RETRY_DAY}, each after the one before;
     * an empty list retries nothing.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value.
     */
    public static function retryDaysProblem(string|int|bool|array $value): ?string
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > self::MOST_RETRIES) {
            return 'The retry days are a list of no more than '.self::MOST_RETRIES.' days.';
        }
        $before = 0;
        foreach ($value as $day) {
            if (! is_int($day) || $day <= $before || $day > self::LATEST_RETRY_DAY) {
                return 'Each retry day is a whole number from 1 to '.self::LATEST_RETRY_DAY.', after the one before.';
            }
            $before = $day;
        }

        return null;
    }

    /**
     * The retry days a stored value gives, as {@see retryDaysProblem()} holds them.
     *
     * @param  array<array-key, mixed>  $value  The stored value.
     * @return list<int>
     */
    public static function retryDays(array $value): array
    {
        return array_values(array_filter($value, is_int(...)));
    }
}
