<?php

declare(strict_types=1);

namespace App\Support\Search;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of search (docs/design.md ADM-13, INT-13, SEC-48): which search plugin is used, and how
 * long one search may take at the engine.
 */
final readonly class SearchSettings
{
    /**
     * The id of the search plugin used. Empty means the first search plugin in use, in name order. One
     * search plugin is used at a time.
     */
    public const string PLUGIN = 'searchPlugin';

    /**
     * The seconds one call that finds may take at the engine before it is a fault and the search is
     * answered as not working now: the largest cost of a search is held to it (SEC-48).
     */
    public const string FIND_SECONDS = 'searchFindSeconds';

    /** The seconds a search may take until the setting is changed. */
    public const int DEFAULT_FIND_SECONDS = 2;

    /** The most seconds the setting may give: a search answers a person who is waiting. */
    public const int MOST_FIND_SECONDS = 10;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::PLUGIN, SettingType::Text, ''),
            new SettingDeclaration(self::FIND_SECONDS, SettingType::Integer, self::DEFAULT_FIND_SECONDS),
        ];
    }
}
