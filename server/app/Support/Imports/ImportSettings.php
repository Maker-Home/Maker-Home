<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of the import (docs/design.md MIG-2, MIG-3, D175, R86, R88).
 *
 * Which plan here an imported membership's plan is, by this map kept by source, `{"<source's name>":
 * {"<source's plan id>": "<plan's public id>"}}`. An entry wins over the plan a run made from the source's
 * plan; a plan of the source the map does not name, and that no run made a plan for, gets a plan made and
 * linked by the next run that reads it (MIG-2). An entry that names no plan here is refused when the map is
 * set.
 *
 * Which certifications here each of a source's groups stands for (CERT-12): the import grants them to the
 * people in the group, by this map kept by source, `{"<source's name>": {"<source's group id>":
 * ["<certification's public id>", ...]}}`. An entry that is an empty list marks a group that stands for no
 * certification; an entry wins over the certification a run made for the group; a group the map does not
 * name, and that no run made a certification for, gets a certification made and linked by the next run that
 * reads it. An entry that names something that is no certification here is refused when the map is set.
 *
 * Which of a source's events are events of type Event, and which are classes (MIG-2, MIG-6): the tags that mark an
 * event of type Event, by this list kept by source, `{"<source's name>": ["<tag>", ...]}`, each compared with an
 * event's tags trimmed and without regard to case. An event that carries any of them is an event of type Event, and
 * so is an event with no tag; every other session is a session of the program its whole title names, made from
 * the event where none exists. A tag that is empty, or given twice, is refused when the list is set.
 *
 * Which titles of a source's events are events of type Event whatever their tags (MIG-2), by this list kept by
 * source, `{"<source's name>": ["<title>", ...]}`, each compared as a title is
 * ({@see ProgramNameMatch::normalized()}): an event whose title is listed is an event of type Event, makes no program
 * and is a class of none, so an admin marks here a gathering the source tags as a subject. A title that is
 * nothing as it is compared, one given twice, or more than {@see MOST_EVENT_TITLES} for a source, is
 * refused when the list is set.
 *
 * Which certifications a program the import makes from a title grants (MIG-2, CERT-3), by this map kept by
 * source and by the title as it is compared ({@see ProgramNameMatch::normalized()}), `{"<source's name>":
 * {"<title>": ["<certification's public id>", ...]}}`, each title kept as the admin typed it and compared
 * as a title is. An entry that is an empty list says the program grants nothing; an entry wins over the
 * certification whose name is the same words as the title; a title the map does not name grants that one
 * certification where there is exactly one. An entry that names something that is no certification here,
 * or a title named twice, is refused when the map is set.
 *
 * Which area the certification of a class's teachers starts in (MIG-2, CERT-11), by this map kept by source
 * and by each category's name as the import gives it, `{"<source's name>": {"<category's name>": "<area's
 * public id>" | null}}`, each name compared trimmed and without regard to case ({@see tagCompared()}). The import
 * places the certification of a class it makes in the area the map names for the first of the class's
 * categories it names one for; null names none, as a category the map leaves out does. A name that is empty,
 * one named twice, or an entry that names no area in use here, is refused when the map is set.
 *
 * Which category a session of a source that carries no tag is given (MIG-2), `{"<source's name>":
 * "<category's public id>"}`: such a session is an event of type Event in that category, and where the setting
 * names none for the source it is listed as not placed. An entry that names no category in use is refused
 * when it is set.
 *
 * Which chat transport the chat accounts a source's people carry are at, `{"<source's name>": "<the chat
 * transport's plugin id>"}`: the import ties a person to the account the source names for them at the
 * transport this map names for that source; for a source it does not name, at the one chat transport in use
 * that carries chat, and at none where two or more are (SLK-2).
 *
 * How long one run may take on a worker, in seconds: a run is one job, since a dry run's placing is one
 * transaction and cannot be split, and a run over its limit is failed and never tried again. A value outside {@see LEAST_RUN_SECONDS} to
 * {@see MOST_RUN_SECONDS} is refused when it is set, and held inside them when it is read, and the
 * queue's `retry_after` is above the most, so a run still working is never taken by a second worker. And
 * how many days a run and its lists are kept.
 *
 * How a member brought by the import is asked for the agreements not on file and the ID check (MIG-24):
 * whether they are asked at all, off until an admin turns it on, how many days apart the notices of each are, from {@see LEAST_REMINDER_DAYS} to
 * {@see MOST_REMINDER_DAYS}, and how many of each are sent in all, from {@see LEAST_REMINDER_COUNT} to
 * {@see MOST_REMINDER_COUNT}, the first notice among them.
 *
 * How the import keeps the mirror current by itself (MIG-6): whether the schedule starts runs at all, off
 * until an admin turns it on; how many minutes apart its runs are, from {@see LEAST_INCREMENTAL_RUN_MINUTES}
 * to {@see MOST_INCREMENTAL_RUN_MINUTES}; and how many days apart its full runs are, from
 * {@see LEAST_FULL_RUN_DAYS} to {@see MOST_FULL_RUN_DAYS}.
 */
final readonly class ImportSettings
{
    /** The map of each source's plans to plans here. */
    public const string PLAN_MAP = 'importPlanMap';

    /** The map of each source's groups to certifications here. */
    public const string CERTIFICATION_MAP = 'importCertificationMap';

    /** The tags that mark each source's events of type Event. */
    public const string EVENT_TAGS = 'importEventTags';

    /** The titles of each source's events that are events of type Event whatever their tags. */
    public const string EVENT_TITLES = 'importEventTitles';

    /** The most titles the setting lists for one source. */
    public const int MOST_EVENT_TITLES = 200;

    /** The map of each source's class titles to the certifications the program made from each grants. */
    public const string PROGRAM_CERTIFICATION_MAP = 'importProgramCertificationMap';

    /** The map of each source's categories to the area the certification of a class's teachers starts in. */
    public const string CATEGORY_AREA_MAP = 'importCategoryAreaMap';

    /** The category each source's events with no tag are given. */
    public const string UNTAGGED_EVENT_CATEGORY = 'importUntaggedEventCategory';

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
     * Whether members brought by the import are asked for what they lack. Turned on, each day every member
     * brought by the import who has an agreement the areas at the top list not on file, or no ID check on
     * record where they list it, starts being asked for it by email or chat message, with reminders, until
     * they have done it or are no longer a member. Off, nobody is asked and nothing is sent; turned on
     * again, each person's reminders go on from where they stopped.
     */
    public const string ASKING_ENABLED = 'importedMembersAskingEnabled';

    /** How many days apart the notices that ask a member brought by the import for what they lack are. */
    public const string REMINDER_DAYS = 'importedMembersReminderDays';

    /** The days apart until the setting is changed. */
    public const int DEFAULT_REMINDER_DAYS = 7;

    /** The fewest days apart the setting takes. */
    public const int LEAST_REMINDER_DAYS = 1;

    /** The most days apart the setting takes. */
    public const int MOST_REMINDER_DAYS = 60;

    /** How many notices of each thing a member brought by the import is sent in all, the first among them. */
    public const string REMINDER_COUNT = 'importedMembersReminderCount';

    /** The notices of each until the setting is changed. */
    public const int DEFAULT_REMINDER_COUNT = 4;

    /** The fewest notices of each the setting takes. */
    public const int LEAST_REMINDER_COUNT = 1;

    /** The most notices of each the setting takes. */
    public const int MOST_REMINDER_COUNT = 12;

    /** How many minutes apart the runs the schedule starts are, counted from when the last one began. */
    public const string INCREMENTAL_RUN_MINUTES = 'importIncrementalRunMinutes';

    /** The minutes apart until the setting is changed. */
    public const int DEFAULT_INCREMENTAL_RUN_MINUTES = 15;

    /** The fewest minutes apart the setting takes: the schedule's tick. */
    public const int LEAST_INCREMENTAL_RUN_MINUTES = 1;

    /** The most minutes apart the setting takes: a day. */
    public const int MOST_INCREMENTAL_RUN_MINUTES = 1440;

    /** How many days apart the full runs the schedule starts are, counted from when the last one began. */
    public const string FULL_RUN_DAYS = 'importFullRunDays';

    /** The days apart until the setting is changed. */
    public const int DEFAULT_FULL_RUN_DAYS = 7;

    /** The fewest days apart the setting takes. */
    public const int LEAST_FULL_RUN_DAYS = 1;

    /** The most days apart the setting takes. */
    public const int MOST_FULL_RUN_DAYS = 365;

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
            new SettingDeclaration(self::EVENT_TAGS, SettingType::Structured, [], keyed: true),
            new SettingDeclaration(self::EVENT_TITLES, SettingType::Structured, [], keyed: true),
            new SettingDeclaration(self::PROGRAM_CERTIFICATION_MAP, SettingType::Structured, [], keyed: true),
            new SettingDeclaration(self::CATEGORY_AREA_MAP, SettingType::Structured, [], keyed: true),
            new SettingDeclaration(self::UNTAGGED_EVENT_CATEGORY, SettingType::Structured, [], keyed: true),
            new SettingDeclaration(self::CHAT_TRANSPORT, SettingType::Structured, [], keyed: true),
            new SettingDeclaration(self::RUN_SECONDS, SettingType::Integer, self::DEFAULT_RUN_SECONDS),
            new SettingDeclaration(self::KEEP_DAYS, SettingType::Integer, self::DEFAULT_KEEP_DAYS),
            new SettingDeclaration(self::ASKING_ENABLED, SettingType::Boolean, false),
            new SettingDeclaration(self::REMINDER_DAYS, SettingType::Integer, self::DEFAULT_REMINDER_DAYS),
            new SettingDeclaration(self::REMINDER_COUNT, SettingType::Integer, self::DEFAULT_REMINDER_COUNT),
            new SettingDeclaration(self::INCREMENTAL_RUN_MINUTES, SettingType::Integer, self::DEFAULT_INCREMENTAL_RUN_MINUTES),
            new SettingDeclaration(self::FULL_RUN_DAYS, SettingType::Integer, self::DEFAULT_FULL_RUN_DAYS),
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
     * each an object of the source's group ids, each a list of public ids of certifications here, or an
     * empty list, which marks a group that stands for no certification. An entry that names something that
     * is no certification here is refused when it is set, so none is dropped without a word.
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
                if (! is_array($certifications) || ! array_is_list($certifications)) {
                    return "The certification map's entry for {$source}'s group {$group} is a list of certifications, empty for a group that is not a certification.";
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
     * What is wrong with a value of the tags that mark an event of type Event, or null when it is one: an object of
     * sources, each a list of tags, none empty and none given twice, trimmed and without regard to case.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value given.
     */
    public static function eventTagsProblem(string|int|bool|array $value): ?string
    {
        if (! is_array($value) || (array_is_list($value) && $value !== [])) {
            return 'The tags that mark an event of type Event are an object of import sources by name.';
        }
        foreach ($value as $source => $tags) {
            if (! is_array($tags) || ! array_is_list($tags)) {
                return "The entry for {$source} is a list of tags.";
            }
            $seen = [];
            foreach ($tags as $tag) {
                if (! is_string($tag) || self::tagCompared($tag) === '') {
                    return "The entry for {$source} has a tag that is empty.";
                }
                $compared = self::tagCompared($tag);
                if (isset($seen[$compared])) {
                    return "The entry for {$source} names the tag ".trim($tag).' twice.';
                }
                $seen[$compared] = true;
            }
        }

        return null;
    }

    /**
     * What is wrong with a value of the titles that mark an event of type Event, or null when it is one: an object
     * of sources, each a list of at most {@see MOST_EVENT_TITLES} titles, none nothing and none given
     * twice as they are compared.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value given.
     */
    public static function eventTitlesProblem(string|int|bool|array $value): ?string
    {
        if (! is_array($value) || (array_is_list($value) && $value !== [])) {
            return 'The titles of events of type Event are an object of import sources by name.';
        }
        foreach ($value as $source => $titles) {
            if (! is_array($titles) || ! array_is_list($titles)) {
                return "The entry for {$source} is a list of titles.";
            }
            if (count($titles) > self::MOST_EVENT_TITLES) {
                return "The entry for {$source} lists more than ".self::MOST_EVENT_TITLES.' titles.';
            }
            $seen = [];
            foreach ($titles as $title) {
                if (! is_string($title) || ProgramNameMatch::normalized($title) === '') {
                    return "The entry for {$source} has a title that is empty.";
                }
                $compared = ProgramNameMatch::normalized($title);
                if (isset($seen[$compared])) {
                    return "The entry for {$source} names the title ".trim($title).' twice.';
                }
                $seen[$compared] = true;
            }
        }

        return null;
    }

    /**
     * A tag as the setting and a session's tags are compared: trimmed, in lower case.
     *
     * @param  string  $tag  The tag.
     */
    public static function tagCompared(string $tag): string
    {
        return mb_strtolower(trim($tag));
    }

    /**
     * What is wrong with a value of the program certification map, or null when it is one: an object of
     * sources, each an object of class titles, each a list of public ids of certifications here, or an
     * empty list, which says the program made from the title grants nothing. A title that is nothing as it is
     * compared, or that is named twice as it is compared, is refused, and so is an entry that names
     * something that is no certification here.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value given.
     * @param  \Closure(string): bool  $isCertification  Whether a public id names a certification here.
     */
    public static function programCertificationMapProblem(string|int|bool|array $value, \Closure $isCertification): ?string
    {
        if (! is_array($value) || (array_is_list($value) && $value !== [])) {
            return 'The program certification map is an object of import sources by name.';
        }
        foreach ($value as $source => $titles) {
            if (! is_array($titles) || (array_is_list($titles) && $titles !== [])) {
                return "The program certification map's entry for {$source} is an object of class titles.";
            }
            $seen = [];
            foreach ($titles as $title => $certifications) {
                $compared = ProgramNameMatch::normalized((string) $title);
                if ($compared === '') {
                    return "The program certification map's entry for {$source} has a title that is empty.";
                }
                if (isset($seen[$compared])) {
                    return "The program certification map's entry for {$source} names the title {$title} twice.";
                }
                $seen[$compared] = true;
                if (! is_array($certifications) || ! array_is_list($certifications)) {
                    return "The program certification map's entry for {$source}'s title {$title} is a list of certifications, empty for a program that grants none.";
                }
                foreach ($certifications as $certificationId) {
                    if (! is_string($certificationId) || ! $isCertification($certificationId)) {
                        return "The program certification map's entry for {$source}'s title {$title} names no certification here.";
                    }
                }
            }
        }

        return null;
    }

    /**
     * What is wrong with a value of the category area map, or null when it is one: an object of sources, each
     * an object of category names, each the public id of an area in use here, or null for none. A name that is
     * empty as it is compared, or named twice as it is compared, is refused, and so is an entry that names no
     * area in use here.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value given.
     * @param  \Closure(string): bool  $isAreaInUse  Whether a public id names an area in use here.
     */
    public static function categoryAreaMapProblem(string|int|bool|array $value, \Closure $isAreaInUse): ?string
    {
        if (! is_array($value) || (array_is_list($value) && $value !== [])) {
            return 'The category area map is an object of import sources by name.';
        }
        foreach ($value as $source => $categories) {
            if (! is_array($categories) || (array_is_list($categories) && $categories !== [])) {
                return "The category area map's entry for {$source} is an object of category names.";
            }
            $seen = [];
            foreach ($categories as $category => $areaId) {
                $compared = self::tagCompared((string) $category);
                if ($compared === '') {
                    return "The category area map's entry for {$source} has a category that is empty.";
                }
                if (isset($seen[$compared])) {
                    return "The category area map's entry for {$source} names the category {$category} twice.";
                }
                $seen[$compared] = true;
                if ($areaId !== null && (! is_string($areaId) || ! $isAreaInUse($areaId))) {
                    return "The category area map's entry for {$source}'s category {$category} names no area in use here.";
                }
            }
        }

        return null;
    }

    /**
     * What is wrong with a value of the category of sessions with no tag, or null when it is one: an object
     * of sources, each the public id of a category in use.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value given.
     * @param  \Closure(string): bool  $isCategoryInUse  Whether a public id names a category in use here.
     */
    public static function untaggedCategoryProblem(string|int|bool|array $value, \Closure $isCategoryInUse): ?string
    {
        if (! is_array($value) || (array_is_list($value) && $value !== [])) {
            return 'The category of events with no tag is an object of import sources by name.';
        }
        foreach ($value as $source => $categoryId) {
            if (! is_string($categoryId) || ! $isCategoryInUse($categoryId)) {
                return "The entry for {$source} names no category in use here.";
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
