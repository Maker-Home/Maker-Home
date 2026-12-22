<?php

declare(strict_types=1);

namespace App\Support\NoShows;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of the no-show policy (docs/design.md EVT-21): the days back a no-show's step counts the
 * others, the days of the block each step calls for, and whether a no-show at an event with no seat limit
 * counts, and the days after a session's attendance is submitted that its no-shows may be appealed.
 */
final readonly class NoShowSettings
{
    /** How many days before a session ended the person's other counted no-shows count toward its step. */
    public const string WINDOW_DAYS = 'noShowWindowDays';

    /** The days of the block each step from the second calls for: a list of whole numbers. */
    public const string BLOCK_DAYS = 'noShowBlockDays';

    /** Whether a no-show at a session with no seat limit counts. */
    public const string COUNTS_WITHOUT_SEAT_LIMIT = 'noShowCountsWithoutSeatLimit';

    /**
     * How many days after the day a session's attendance was submitted its no-shows may be appealed: appeals
     * close at the start of the organization's day after the last of them (EVT-22).
     */
    public const string APPEAL_DAYS = 'noShowAppealDays';

    /** The default window, a year. */
    public const int DEFAULT_WINDOW_DAYS = 365;

    /** The default days of the blocks: the first for the second step, the last for every later one. */
    public const array DEFAULT_BLOCK_DAYS = [30, 60, 90];

    /** The default days to appeal, a week. */
    public const int DEFAULT_APPEAL_DAYS = 7;

    /** The fewest days to appeal. */
    public const int FEWEST_APPEAL_DAYS = 1;

    /** The most days to appeal. */
    public const int MOST_APPEAL_DAYS = 90;

    /** The most steps the list of block days names. */
    public const int MOST_BLOCK_STEPS = 10;

    /** The longest block, in days. */
    public const int LONGEST_BLOCK_DAYS = 365;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::WINDOW_DAYS, SettingType::Integer, self::DEFAULT_WINDOW_DAYS),
            new SettingDeclaration(self::BLOCK_DAYS, SettingType::Structured, self::DEFAULT_BLOCK_DAYS, itemType: SettingType::Integer),
            new SettingDeclaration(self::COUNTS_WITHOUT_SEAT_LIMIT, SettingType::Boolean, false),
            new SettingDeclaration(self::APPEAL_DAYS, SettingType::Integer, self::DEFAULT_APPEAL_DAYS),
        ];
    }

    /**
     * What is wrong with a value of the block days; null when nothing is. The days are a list of 1 to
     * {@see MOST_BLOCK_STEPS} whole numbers from 1 to {@see LONGEST_BLOCK_DAYS}, none less than the one
     * before.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value.
     */
    public static function blockDaysProblem(string|int|bool|array $value): ?string
    {
        if (! is_array($value) || ! array_is_list($value) || $value === [] || count($value) > self::MOST_BLOCK_STEPS) {
            return 'The block days are a list of 1 to '.self::MOST_BLOCK_STEPS.' numbers of days.';
        }
        $before = 1;
        foreach ($value as $days) {
            if (! is_int($days) || $days < $before || $days > self::LONGEST_BLOCK_DAYS) {
                return 'Each number of block days is a whole number from 1 to '.self::LONGEST_BLOCK_DAYS.', and none is less than the one before.';
            }
            $before = $days;
        }

        return null;
    }

    /**
     * The days of the block a step calls for, as {@see blockDaysProblem()} holds a stored value: the first
     * for step 2, the last for every later step.
     *
     * @param  array<array-key, mixed>  $value  The stored value.
     * @param  int  $step  The step, 2 or more.
     *
     * @throws \LogicException For a step below 2, which calls for no block, or a value with no days.
     */
    public static function blockDays(array $value, int $step): int
    {
        $days = array_values(array_filter($value, is_int(...)));
        if ($step < 2 || $days === []) {
            throw new \LogicException('Only a step from the second calls for a block, from a list of days.');
        }

        return $days[min($step - 2, count($days) - 1)];
    }
}
