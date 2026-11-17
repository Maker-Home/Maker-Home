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
 * "<plan's public id>"}}`. A membership on a plan the map does not name is not placed, and listed with
 * the source's id for its plan; an entry that names no plan here is refused when the map is set.
 *
 * Which certifications here each of a source's groups stands for (CERT-12): the import grants them to the
 * people in the group, by this map kept by source, `{"<source's name>": {"<source's group id>":
 * ["<certification's public id>", ...]}}`. A group the map does not name brings nothing; an entry that
 * names no certification here is refused when the map is set.
 *
 * Which chat transport the chat accounts a source's people carry are at: the import ties a person to
 * the account the source names for them only at the transport this map names for that source, `{"<source's
 * name>": "<the chat transport's plugin id>"}`, and ties nothing for a source it does not name.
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

    /** The map of each source's groups to certifications here. */
    public const string CERTIFICATION_MAP = 'importCertificationMap';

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
     * The declarations: the maps are empty until someone fills them, and each is an object by source
     * name, empty or not, so it is changed in place by a patch (OPS-16).
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::PLAN_MAP, SettingType::Structured, [], keyed: true),
            new SettingDeclaration(self::CERTIFICATION_MAP, SettingType::Structured, [], keyed: true),
            new SettingDeclaration(self::CHAT_TRANSPORT, SettingType::Structured, [], keyed: true),
            new SettingDeclaration(self::RUN_SECONDS, SettingType::Integer, self::DEFAULT_RUN_SECONDS),
            new SettingDeclaration(self::KEEP_DAYS, SettingType::Integer, self::DEFAULT_KEEP_DAYS),
        ];
    }

    /**
     * What is wrong with a value of the plan map, or null when it is one: an object of sources, each an
     * object of the source's plan ids, each the public id of a plan here. An entry that names no plan here
     * is refused when it is set, so none is dropped without a word (migration steps 3.2 and 3.3).
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value given.
     * @param  \Closure(string): bool  $isPlan  Whether a public id names a plan here.
     */
    public static function planMapProblem(string|int|bool|array $value, \Closure $isPlan): ?string
    {
        if (! is_array($value) || (array_is_list($value) && $value !== [])) {
            return 'The plan map is an object of import sources by name.';
        }
        foreach ($value as $source => $plans) {
            if (! is_array($plans) || (array_is_list($plans) && $plans !== [])) {
                return "The plan map's entry for {$source} is an object of the source's plan ids.";
            }
            foreach ($plans as $reference => $planId) {
                if (! is_string($planId) || ! $isPlan($planId)) {
                    return "The plan map's entry for {$source}'s plan {$reference} names no plan here.";
                }
            }
        }

        return null;
    }

    /**
     * What is wrong with a value of the certification map, or null when it is one: an object of sources,
     * each an object of the source's group ids, each a list of one or more public ids of certifications
     * here. An entry that names no certification is refused when it is set, so none is dropped without a
     * word.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value given.
     * @param  \Closure(string): bool  $isCertification  Whether a public id names a certification here.
     */
    public static function certificationMapProblem(string|int|bool|array $value, \Closure $isCertification): ?string
    {
        if (! is_array($value) || (array_is_list($value) && $value !== [])) {
            return 'The certification map is an object of import sources by name.';
        }
        foreach ($value as $source => $groups) {
            if (! is_array($groups) || (array_is_list($groups) && $groups !== [])) {
                return "The certification map's entry for {$source} is an object of the source's group ids.";
            }
            foreach ($groups as $group => $certifications) {
                if (! is_array($certifications) || $certifications === [] || ! array_is_list($certifications)) {
                    return "The certification map's entry for {$source}'s group {$group} is a list of one or more certifications.";
                }
                foreach ($certifications as $certificationId) {
                    if (! is_string($certificationId) || ! $isCertification($certificationId)) {
                        return "The certification map's entry for {$source}'s group {$group} names no certification here.";
                    }
                }
            }
        }

        return null;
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
