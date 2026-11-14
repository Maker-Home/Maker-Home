<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of the import (docs/design.md MIG-2, MIG-3, D175, R86, R88).
 *
 * Which plan here an imported membership's plan is: plans are entered by hand by the treasurer, so the
 * import never makes one; it reads this map, kept by source, `{"<source's name>": {"<source's plan id>":
 * "<plan's public id>"}}`. A membership on a plan the map does not name is not placed.
 *
 * Which chat transport the chat accounts a source's people carry are at: the import ties a person to
 * the account the source names for them only at the transport this map names for that source, `{"<source's
 * name>": "<the chat transport's provider id>"}`, and ties nothing for a source it does not name.
 *
 * How long one run may take on a worker, in seconds: a run is one job, tried once, since a dry run's
 * placing is one transaction and cannot be split. A value outside {@see LEAST_RUN_SECONDS} to
 * {@see MOST_RUN_SECONDS} is refused when it is set, and held inside them when it is read, and the
 * queue's `retry_after` is above the most, so a run still working is never taken by a second worker. And
 * how many days a run and its lists are kept.
 */
final readonly class ImportSettings
{
    /** The map of each source's plans to plans here. */
    public const string PLAN_MAP = 'importPlanMap';

    /** The chat transport of each source's chat accounts. */
    public const string CHAT_TRANSPORT = 'importChatTransport';

    /** The seconds one run may take on a worker. */
    public const string RUN_SECONDS = 'importRunSeconds';

    /** The seconds until the setting is changed. */
    public const int DEFAULT_RUN_SECONDS = 1800;

    /** The fewest seconds the setting gives a run: the worker's own limit for any job. */
    public const int LEAST_RUN_SECONDS = 60;

    /** The most seconds the setting gives a run, below the queue's `retry_after`. */
    public const int MOST_RUN_SECONDS = 3600;

    /** How many days a run and its lists are kept, but for each source's latest finished run. */
    public const string KEEP_DAYS = 'importRunKeepDays';

    /** The days until the setting is changed. */
    public const int DEFAULT_KEEP_DAYS = 90;

    /**
     * The declarations: the maps are empty until someone fills them.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::PLAN_MAP, SettingType::Structured, []),
            new SettingDeclaration(self::CHAT_TRANSPORT, SettingType::Structured, []),
            new SettingDeclaration(self::RUN_SECONDS, SettingType::Integer, self::DEFAULT_RUN_SECONDS),
            new SettingDeclaration(self::KEEP_DAYS, SettingType::Integer, self::DEFAULT_KEEP_DAYS),
        ];
    }

    /**
     * A run's time limit from the setting's value, held inside its bounds.
     *
     * @param  int  $seconds  The setting's value.
     */
    public static function runSeconds(int $seconds): int
    {
        return min(max($seconds, self::LEAST_RUN_SECONDS), self::MOST_RUN_SECONDS);
    }
}
