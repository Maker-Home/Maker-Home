<?php

declare(strict_types=1);

namespace App\Support\Reports;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings the reports part reads (docs/design.md REP-8, API-5).
 *
 * `reportRunKeepHours` is how long a run's kept result, and the file of an export made from it, stand
 * before they are purged; `reportRowLimit` is the most rows one run keeps, so no run costs more than
 * that, and a run that found more says so. A run is not paged: every read of it decodes its whole kept
 * result and loads the people its rows name, so the most it may be set to is what one request can carry
 * ({@see ROW_LIMIT_CEILING}).
 */
final class ReportsSettings
{
    /** How long a run is kept, in hours. */
    public const string RUN_KEEP_HOURS = 'reportRunKeepHours';

    /** The most rows one run keeps. */
    public const string ROW_LIMIT = 'reportRowLimit';

    /** The highest the most rows one run keeps may be set: what one read of a run can carry. */
    public const int ROW_LIMIT_CEILING = 10_000;

    /** How many days a task waits on a list before the report of task lists waiting counts it as waiting too long. */
    public const string TASK_LIST_WAIT_DAYS = 'boardSummaryTaskListWaitDays';

    /**
     * The settings this part declares.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::RUN_KEEP_HOURS, SettingType::Integer, 24),
            new SettingDeclaration(self::ROW_LIMIT, SettingType::Integer, self::ROW_LIMIT_CEILING),
            new SettingDeclaration(self::TASK_LIST_WAIT_DAYS, SettingType::Integer, 7),
        ];
    }

    /**
     * What each setting must be beyond its type, by name: given a value, what is wrong with it, or null.
     *
     * @return array<string, \Closure(string|int|bool|array<array-key, mixed>): ?string>
     */
    public static function checks(): array
    {
        return [
            self::RUN_KEEP_HOURS => static fn (string|int|bool|array $hours): ?string => is_int($hours) && $hours >= 1 && $hours <= 24 * 31 ? null : 'From 1 to 744 hours.',
            self::ROW_LIMIT => static fn (string|int|bool|array $rows): ?string => is_int($rows) && $rows >= 1 && $rows <= self::ROW_LIMIT_CEILING ? null : 'From 1 to '.self::ROW_LIMIT_CEILING.' rows.',
            self::TASK_LIST_WAIT_DAYS => static fn (string|int|bool|array $days): ?string => is_int($days) && $days >= 1 ? null : 'At least 1 day.',
        ];
    }
}
