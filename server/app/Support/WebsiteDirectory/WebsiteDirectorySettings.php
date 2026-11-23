<?php

declare(strict_types=1);

namespace App\Support\WebsiteDirectory;

use App\Enums\SettingType;
use App\Http\Middleware\CountTarget;
use App\Support\SettingDeclaration;

/**
 * The settings of the website directory part, by name, with their defaults (docs/design.md DIR-2): how many
 * searches of the website directory one member may make a minute. It is a count of its own, apart from
 * the signed-in member's class's count for one target, so the website directory's brake is set by itself, low
 * enough that a member cannot walk the whole directory in a few minutes, and the reads of one entry and
 * of its photo stay under the class's count ({@see CountTarget::caller()}).
 */
final class WebsiteDirectorySettings
{
    /** How many searches of the website directory one member may make a minute (DIR-2). */
    public const string SEARCHES_PER_MINUTE = 'websiteDirectorySearchesPerMinute';

    /**
     * The searches a minute until the setting is changed: enough for a person looking for someone, a
     * page at a time, and few enough that every page of a large directory takes a long sitting.
     */
    public const int DEFAULT_SEARCHES_PER_MINUTE = 4;

    /**
     * Every setting of the part, as it is declared.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [new SettingDeclaration(self::SEARCHES_PER_MINUTE, SettingType::Integer, self::DEFAULT_SEARCHES_PER_MINUTE)];
    }
}
