<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\DestinationsSection;
use App\ApiClient\ImportRunsSection;
use App\ApiClient\Plugin;
use App\ApiClient\PluginDetailLine;
use App\ApiClient\PluginProblemLine;
use App\ApiClient\PluginSectionType;
use App\ApiClient\PluginSettings;

/**
 * The sections of a plugin's page as `readPlugin` and `listPlugins` answer them (docs/design.md R575):
 * each is there only where the API showed it to the person, so a screen asks here and draws what it is
 * given. A type of section this frontend does not know is passed over.
 */
final class PluginPage
{
    /**
     * The settings section: its state, whether it is used, its settings; null where the person may not
     * see them.
     *
     * @param  Plugin  $plugin  The plugin as the API answered it.
     */
    public static function settings(Plugin $plugin): ?PluginSettings
    {
        foreach ($plugin->sections as $section) {
            if ($section->type === PluginSectionType::Settings && $section->settings !== null) {
                return $section->settings;
            }
        }

        return null;
    }

    /**
     * The problems with its settings the plugin reports, in order; none where there is no such section.
     *
     * @param  Plugin  $plugin  The plugin as the API answered it.
     * @return list<PluginProblemLine>
     */
    public static function problems(Plugin $plugin): array
    {
        foreach ($plugin->sections as $section) {
            if ($section->type === PluginSectionType::Problems && $section->problems !== null) {
                return $section->problems->problems;
            }
        }

        return [];
    }

    /**
     * The lines of the facts section, in order; none where there is no such section.
     *
     * @param  Plugin  $plugin  The plugin as the API answered it.
     * @return list<PluginDetailLine>
     */
    public static function getDetails(Plugin $plugin): array
    {
        foreach ($plugin->sections as $section) {
            if ($section->type === PluginSectionType::Details && $section->details !== null) {
                return $section->details->lines;
            }
        }

        return [];
    }

    /**
     * An import source's section of its runs; null where it is not one, or the person may not see them.
     *
     * @param  Plugin  $plugin  The plugin as the API answered it.
     */
    public static function importRuns(Plugin $plugin): ?ImportRunsSection
    {
        foreach ($plugin->sections as $section) {
            if ($section->type === PluginSectionType::ImportRuns && $section->importRuns !== null) {
                return $section->importRuns;
            }
        }

        return null;
    }

    /**
     * A message transport's section of the destinations a post may go to; null where it has none.
     *
     * @param  Plugin  $plugin  The plugin as the API answered it.
     */
    public static function destinations(Plugin $plugin): ?DestinationsSection
    {
        foreach ($plugin->sections as $section) {
            if ($section->type === PluginSectionType::Destinations && $section->destinations !== null) {
                return $section->destinations;
            }
        }

        return null;
    }

    /**
     * The types of section the page draws, in the API's order, each named once.
     *
     * @param  Plugin  $plugin  The plugin as the API answered it.
     * @return list<PluginSectionType>
     */
    public static function types(Plugin $plugin): array
    {
        $types = [];
        foreach ($plugin->sections as $section) {
            if ($section->type instanceof PluginSectionType && ! in_array($section->type, $types, true)) {
                $types[] = $section->type;
            }
        }

        return $types;
    }
}
